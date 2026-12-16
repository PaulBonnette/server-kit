<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** Newest file under backups.path is younger than backups.max_age (26 hours); a server with backups off fails. */
class BackupAge extends Check
{
    public function name(): string { return 'backups'; }

    public function category(): string { return 'backup'; }

    /** The folder to look in; empty when backups are off. */
    private static function path(Server $server): string
    {
        return (string) (Backups::settings($server)['path'] ?? '');
    }

    public function advice(Server $server): ?string
    {
        $path = self::path($server);
        if (self::ours($server)) {
            return "composer server backups --server={$server->name} makes a backup now and checks what it needs.";
        }
        if (! str_starts_with($path, '/') && $server->path !== null) {
            $path = rtrim($server->path, '/')."/{$path}";
        }

        return "Check that your backup job runs and writes there: composer server run --server={$server->name} -- ls -lt ".self::arg($path);
    }

    /** Whether the backups are made by spatie/laravel-backup, which server-kit can run. */
    private static function ours(Server $server): bool
    {
        return str_starts_with($server->type, 'laravel') && Backups::spatie(Backups::folder($server));
    }

    public function command(Server $server): ?string
    {
        if (self::path($server) === '') {
            return null;
        }
        $path = self::path($server);
        // A path without a leading / is inside the app's folder, so one setting serves every app.
        if (str_starts_with($path, '/') || $server->path === null) {
            $find = 'p='.self::arg($path);
        } else {
            $find = 'd='.self::arg($server->path).'; [ -d "$d/current" ] && d="$d/current"; p="$d"/'.self::arg($path);
        }

        $files = (string) (Backups::settings($server)['files'] ?? '');
        $files = $files === '' ? '' : ' -name '.self::arg($files);

        return <<<SH
        {$find}
        echo "now=\$(date +%s)"
        out=\$(asroot find "\$p" -type f{$files} -printf '%T@ %s %p\\n' 2>/dev/null)
        [ -z "\$out" ] && out=\$(find "\$p" -type f{$files} -printf '%T@ %s %p\\n' 2>/dev/null)
        echo "count=\$(printf '%s' "\$out" | grep -c .)"
        printf '%s\\n' "\$out" | sort -n | tail -1 | sed 's/^/newest=/'
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $path = self::path($server);
        if ($path === '') {
            $off = Result::fail('backups are off: nothing checks that this server is backed up');
            if (str_starts_with($server->type, 'laravel')) {
                return $off->withHint("composer server backups --server={$server->name} sets up a nightly database backup.\n"
                    ."Or, if something else backs it up, name its folder in config/server-kit.php: 'backups' => ['path' => '/var/backups/myapp']");
            }

            return $off
                ->withHint("Add the folder your backups are written to, in config/server-kit.php: 'backups' => ['path' => '/var/backups/myapp'], then: composer server health --server={$server->name}");
        }
        $p = $output->pairs();

        if ((int) ($p['count'] ?? 0) === 0 || empty($p['newest'])) {
            return Result::fail("no backups found in {$path} (or not readable)");
        }

        [$mtime, $size, $file] = array_pad(explode(' ', $p['newest'], 3), 3, '');
        $age = (int) $p['now'] - (int) $mtime;
        $maxAge = (string) (Backups::settings($server)['max_age'] ?? '26 hours');
        $limit = self::seconds($maxAge);
        $mb = round(((int) $size) / 1048576, 1);
        $text = 'newest '.self::ago($age)." ({$mb} MB, {$p['count']} files)";

        if ((int) $size === 0) {
            return Result::fail("newest backup is empty: {$file}");
        }

        return $age > $limit
            ? Result::fail('newest backup is '.self::ago($age)." old (limit {$maxAge})", [$file])
            : Result::ok($text, [$file]);
    }
}
