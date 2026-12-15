<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Oneshot systemd services (run by timers): last run succeeded and is recent.
 * Config: 'jobs' => ['sensor-upload.service' => '15 minutes'].
 */
class Jobs extends Check
{
    public function name(): string { return 'jobs'; }

    public function category(): string { return 'jobs'; }

    public function applies(Server $server): bool
    {
        return (array) $server->setting('jobs', []) !== [];
    }

    public function advice(Server $server): ?string
    {
        return "Why it failed: composer server run --server={$server->name} -- sudo journalctl -u <the job named above> -n 30";
    }

    public function command(Server $server): ?string
    {
        $script = 'echo "now=$(date +%s)"'."\n";
        foreach (array_keys((array) $server->setting('jobs', [])) as $unit) {
            $u = self::arg((string) $unit);
            $script .= "echo \"@unit={$unit}\"; bus systemctl show {$u} -p LoadState -p Result -p ExecMainStatus -p ExecMainExitTimestamp --timestamp=unix\n";
        }

        return $script;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $now = (int) ($output->pairs()['now'] ?? time());

        $units = [];
        $current = null;
        foreach ($output->lines() as $line) {
            if (str_starts_with($line, '@unit=')) {
                $current = substr($line, 6);

                continue;
            }
            if ($current !== null && str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $units[$current][$k] = $v;
            }
        }

        $results = [];
        $details = [];
        foreach ((array) $server->setting('jobs', []) as $unit => $maxAge) {
            $u = $units[$unit] ?? [];
            if (($u['LoadState'] ?? '') !== 'loaded') {
                $results[] = $r = Result::fail("{$unit} not found");
            } elseif (! preg_match('/@(\d+)/', $u['ExecMainExitTimestamp'] ?? '', $m)) {
                $results[] = $r = Result::fail("{$unit} has not run since boot");
            } else {
                $age = $now - (int) $m[1];
                $limit = self::seconds($maxAge);
                $results[] = $r = match (true) {
                    ($u['Result'] ?? '') !== 'success' => Result::fail("{$unit} last run failed ({$u['Result']}, exit {$u['ExecMainStatus']}) ".self::ago($age)),
                    $age > $limit => Result::fail("{$unit} last ran ".self::ago($age)." (limit {$maxAge})"),
                    default => Result::ok("{$unit} ok ".self::ago($age)),
                };
            }
            if ($r->status === Status::Fail && str_contains($r->message, 'last run failed')) {
                $results[array_key_last($results)] = $r->withHint("Run it again: composer server fix --server={$server->name} --check=jobs")->withRestart([$unit => 'start']);
            }
            $details[] = $r->status->symbol().' '.($r->message ?: $unit);
        }

        $result = Result::worst($results, implode(', ', array_map(fn ($r) => $r->message, $results)));

        return new Result($result->status, $result->message, $details, $result->hint, restart: $result->restart);
    }
}
