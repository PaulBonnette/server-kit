<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** Newest file under backups.path is younger than backups.max_age. */
class BackupAge extends Check
{
    public function name(): string { return 'backups'; }

    public function category(): string { return 'backup'; }

    public function applies(Server $server): bool
    {
        return is_array($server->setting('backups')) && $server->setting('backups.path');
    }

    public function advice(Server $server): ?string
    {
        return "Check that your backup job runs and writes to the backups path in config/server-kit.php: composer server run --server={$server->name} -- ls -lt <backups path>";
    }

    public function command(Server $server): ?string
    {
        $path = self::arg((string) $server->setting('backups.path'));

        return <<<SH
        echo "now=\$(date +%s)"
        out=\$(asroot find {$path} -type f -printf '%T@ %s %p\\n' 2>/dev/null)
        [ -z "\$out" ] && out=\$(find {$path} -type f -printf '%T@ %s %p\\n' 2>/dev/null)
        echo "count=\$(printf '%s' "\$out" | grep -c .)"
        printf '%s\\n' "\$out" | sort -n | tail -1 | sed 's/^/newest=/'
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $path = $server->setting('backups.path');

        if ((int) ($p['count'] ?? 0) === 0 || empty($p['newest'])) {
            return Result::fail("no backups found in {$path} (or not readable)");
        }

        [$mtime, $size, $file] = array_pad(explode(' ', $p['newest'], 3), 3, '');
        $age = (int) $p['now'] - (int) $mtime;
        $limit = self::seconds((string) $server->setting('backups.max_age', '26 hours'));
        $mb = round(((int) $size) / 1048576, 1);
        $text = 'newest '.self::ago($age)." ({$mb} MB, {$p['count']} files)";

        if ((int) $size === 0) {
            return Result::fail("newest backup is empty: {$file}");
        }

        return $age > $limit
            ? Result::fail('newest backup is '.self::ago($age).' old (limit '.$server->setting('backups.max_age').')', [$file])
            : Result::ok($text, [$file]);
    }
}
