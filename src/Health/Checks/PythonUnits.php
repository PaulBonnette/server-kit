<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * The systemd units deploy installed for a Python project (the list is in
 * /etc/server-kit/units/{alias}): programs that keep running are active, timers
 * are on and will fire, and a timer's last run worked and isn't older than
 * twice the time between runs (SERVER_KIT_n_RUN_EVERY) or python.max_age.
 */
class PythonUnits extends Check
{
    public function name(): string { return 'units'; }

    public function category(): string { return 'python'; }

    public function applies(Server $server): bool
    {
        return $server->app === 'python';
    }

    public function advice(Server $server): ?string
    {
        return "Why: composer server run --server={$server->name} -- sudo journalctl -u <the unit named above> -n 30";
    }

    public function command(Server $server): ?string
    {
        $manifest = escapeshellarg(PythonDeploy::MANIFESTS.'/'.$server->name);

        return <<<SH
        echo "now=\$(date +%s)"
        if [ ! -f {$manifest} ]; then echo "manifest=none"; exit 0; fi
        while read -r kind n; do
          [ -n "\$n" ] || continue
          echo "@unit=\$kind \$n"
          bus systemctl show "\$n" -p LoadState -p ActiveState -p SubState -p Result -p ExecMainStatus -p ExecMainExitTimestamp -p NRestarts --timestamp=unix
        done < {$manifest}
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        if (($p['manifest'] ?? '') === 'none') {
            return Result::skip('nothing deployed yet: composer server deploy');
        }
        $now = (int) ($p['now'] ?? time());

        $units = [];
        $current = null;
        foreach ($output->lines() as $line) {
            if (str_starts_with($line, '@unit=')) {
                $current = substr($line, 6);
                $units[$current] = [];
            } elseif ($current !== null && str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $units[$current][$k] = $v;
            }
        }
        if ($units === []) {
            return Result::warn('the list of units is empty: deploy again');
        }

        $every = PythonDeploy::runEvery($server);
        $maxAge = $server->setting('python.max_age');
        $results = [];
        $details = [];
        foreach ($units as $label => $u) {
            [$kind, $name] = explode(' ', $label, 2);
            $r = self::unit($kind, $name, $u, $now, $every, $maxAge);
            // Down or failed (not just stale or restarting often): starting it again may put it right.
            if ($r->status === Status::Fail && ($u['LoadState'] ?? '') === 'loaded' && ! str_contains($r->message, 'last ran')) {
                $r = $r->withHint("Start it again: composer server fix --server={$server->name} --check=units")->withRestart([$name => 'restart']);
            } elseif (($u['LoadState'] ?? '') !== 'loaded') {
                $r = $r->withHint("Run: composer server deploy --server={$server->name}");
            }
            $results[] = $r;
            $details[] = $r->status->symbol().' '.$r->message;
        }

        $count = count($units);
        $result = Result::worst($results, $count.' unit'.($count === 1 ? '' : 's').' ok: '.implode(', ', array_map(fn ($l) => explode(' ', $l, 2)[1], array_keys($units))));

        return new Result($result->status, $result->message, $details, $result->hint, restart: $result->restart);
    }

    /** @param  array<string, string>  $u  `systemctl show` values */
    private static function unit(string $kind, string $name, array $u, int $now, ?int $every, mixed $maxAge): Result
    {
        if (($u['LoadState'] ?? '') !== 'loaded') {
            return Result::fail("{$name} is not installed");
        }
        $state = $u['ActiveState'] ?? '';

        if ($kind === 'service') {
            $restarts = (int) ($u['NRestarts'] ?? 0);

            return match (true) {
                $state !== 'active' => Result::fail("{$name} is {$state}".(($u['Result'] ?? '') !== '' && ($u['Result'] ?? '') !== 'success' ? " ({$u['Result']})" : '')),
                $restarts >= 3 => Result::warn("{$name} is running but has restarted {$restarts} times since it started"),
                default => Result::ok("{$name} running"),
            };
        }

        if ($kind === 'timer') {
            return $state === 'active' ? Result::ok("{$name} on") : Result::fail("{$name} is {$state}: it will not run");
        }

        // oneshot: run by a timer; the last run worked and is recent
        if (! preg_match('/@(\d+)/', $u['ExecMainExitTimestamp'] ?? '', $m)) {
            return $state === 'activating' ? Result::ok("{$name} running now") : Result::warn("{$name} has not run since boot");
        }
        $age = $now - (int) $m[1];
        $limit = $maxAge !== null ? self::seconds($maxAge) : ($every !== null && $every > 0 ? $every * 120 : null);

        return match (true) {
            ($u['Result'] ?? '') !== 'success' => Result::fail("{$name} last run failed ({$u['Result']}, exit ".($u['ExecMainStatus'] ?? '?').') '.self::ago($age)),
            $limit !== null && $age > $limit => Result::fail("{$name} last ran ".self::ago($age).' (it should run more often)'),
            default => Result::ok("{$name} last ran ".self::ago($age)),
        };
    }
}
