<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** The newest backup (spatie/laravel-backup's zip) is under 26 hours old; a server without backups fails. */
class BackupAge extends Check
{
    public function name(): string
    {
        return 'backups';
    }

    public function category(): string
    {
        return 'backup';
    }

    public function applies(Server $server): bool
    {
        return $server->app === 'laravel';
    }

    public function advice(Server $server): ?string
    {
        return "composer server backups --server={$server->name}  (makes a backup now and checks what it needs)";
    }

    public function command(Server $server): ?string
    {
        if (Backups::settings($server) === null) {
            return null;
        }
        $find = Backups::pathScript($server);

        $files = Backups::settings($server)['files'];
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
        $path = (string) (Backups::settings($server)['path'] ?? '');
        if ($path === '') {
            $own = Backups::own(Backups::folder($server));

            return Result::fail($own !== null ? "this project makes its own ({$own}), which server-kit can't check" : 'there are no backups: nothing checks that this server is backed up')
                ->withHint("composer server backups --server={$server->name}  (sets up nightly backups of the database and files, with spatie/laravel-backup)");
        }
        $p = $output->pairs();

        if ((int) ($p['count'] ?? 0) === 0 || empty($p['newest'])) {
            return Result::fail("no backups found in {$path} (or not readable)");
        }

        [$mtime, $size, $file] = array_pad(explode(' ', $p['newest'], 3), 3, '');
        $age = (int) $p['now'] - (int) $mtime;
        $maxAge = '26 hours';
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
