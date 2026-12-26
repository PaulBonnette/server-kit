<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Vault;

/**
 * A backup vault (sftp-backup): its jobs run, and every source that pushes to it has a fresh backup that was checked,
 * a restore check that worked, and room left. One answer from the vault's ledger for all of them.
 */
class VaultClients extends Check
{
    public function name(): string
    {
        return 'vault';
    }

    public function category(): string
    {
        return 'backup';
    }

    public function applies(Server $server): bool
    {
        return $server->app === 'vault';
    }

    public function advice(Server $server): ?string
    {
        return "composer server setup --server={$server->name} --only=app  (puts the vault's jobs back)";
    }

    public function command(Server $server): ?string
    {
        $timers = implode(' ', array_map(fn ($n) => "server-kit-vault-{$n}.timer", array_keys(Vault::JOBS)));

        return <<<SH
        for t in {$timers}; do echo "timer.\$t=\$(bus systemctl is-active \$t 2>/dev/null | head -1)"; done
        echo "now=\$(date +%s)"
        echo "status=\$(asroot /usr/local/sbin/server-kit-vault status 2>&1 | tr -d '\\n' | head -c 200000)"
        SH;
    }

    private static function age(string $text, int $now): int
    {
        return $now - (int) strtotime($text);
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $now = (int) ($p['now'] ?? time());
        $name = $server->name;

        $down = [];
        foreach (array_keys(Vault::JOBS) as $job) {
            if (($p["timer.server-kit-vault-{$job}.timer"] ?? '') !== 'active') {
                $down[] = $job;
            }
        }
        if ($down !== []) {
            return Result::fail('not running: '.implode(', ', $down).' (the vault is not keeping, rotating or watching backups)')
                ->withHint("composer server setup --server={$name} --only=app  (puts them back)");
        }
        $status = json_decode($p['status'] ?? '', true);
        if (! is_array($status)) {
            return Result::fail("can't read the vault's ledger: ".substr($p['status'] ?? 'no answer', 0, 160))
                ->withHint("composer server setup --server={$name} --only=app  (puts it back)");
        }

        $limit = (int) ($status['max_age_hours'] ?? 26) * 3600;
        $sources = (array) ($status['sources'] ?? []);
        $results = [];
        foreach ((array) $server->setting('vault.sources', []) as $expected) {
            if (! isset($sources[$expected])) {
                $results[] = Result::warn("{$expected} pushes here (BACKUP_TO) but isn't let in yet")
                    ->withHint("Check: composer server vault --server={$name} --add={$expected} --key=FILE.pub");
            }
        }
        if ($sources === [] && $results === []) {
            return Result::warn('no source is let in yet: nothing is backed up here')
                ->withHint("Check: composer server vault --server={$name} --add=NAME --key=FILE.pub");
        }

        foreach ($sources as $source => $s) {
            if (empty($s['enabled'])) {
                $results[] = Result::warn("{$source} is locked out");

                continue;
            }
            $newest = $s['newest'] ?? null;
            $since = $newest['at'] ?? ($s['registered_at'] ?? null);
            if ($since !== null && self::age($since, $now) > $limit) {
                $results[] = Result::fail($newest
                    ? "{$source}: no backup for ".self::ago(self::age($since, $now)).' (limit '.($limit / 3600).'h)'
                    : "{$source} has never sent a backup", $newest ? [$newest['file']] : [])
                    ->withHint("See on {$source}: composer server run --server={$source} -- sudo -u deploy php artisan backup:run");

                continue;
            }
            if ($newest === null) {
                $results[] = Result::warn("{$source} is let in, and has not sent its first backup yet");

                continue;
            }
            $restore = $s['restore'] ?? null;
            $detail = $restore['detail'] ?? '';
            $kb = round(($newest['bytes'] ?? 0) / 1048576, 1);
            if ($restore !== null && $restore['result'] === 'failed') {
                $results[] = Result::fail("{$source}: the newest backup does not restore: {$detail}")
                    ->withHint("Check: composer server run --server={$source} -- sudo -u deploy php artisan backup:run\nCheck: composer server vault --server={$name} --restore={$source}");

                continue;
            }
            if ($restore === null) {
                $results[] = Result::warn("{$source}: newest {$kb} MB ".self::ago(self::age($newest['at'], $now)).'; not restore-checked yet');

                continue;
            }
            $quota = (int) ($s['quota_mb'] ?? 0) * 1048576;
            if ($quota > 0 && ($s['bytes'] ?? 0) > $quota * 0.9) {
                $results[] = Result::warn("{$source}: ".round($s['bytes'] / 1048576).' of '.($quota / 1048576).' MB used: new backups are refused when it is full');

                continue;
            }
            if (! empty($s['rejected']) && self::age($s['rejected'][array_key_last($s['rejected'])]['at'], $now) < 86400) {
                $last = $s['rejected'][array_key_last($s['rejected'])];
                $results[] = Result::warn("{$source}: an upload was refused: {$last['why']}");

                continue;
            }
            $results[] = Result::ok("{$source}: newest {$kb} MB ".self::ago(self::age($newest['at'], $now)).", {$s['files']} kept; ".($restore['result'] === 'ok' ? 'restores: ' : 'checked: ').$detail);
        }

        // All fine: say how each source is, not only that it is.
        $good = array_map(fn (Result $r) => $r->message, array_filter($results, fn (Result $r) => $r->status === Status::Ok));

        return Result::worst($results, implode('; ', $good) ?: count($sources).' sources backed up');
    }
}
