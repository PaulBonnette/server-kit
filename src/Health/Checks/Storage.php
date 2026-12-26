<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Laravel's writable folders work for both writers: the app user (deploys, the
 * scheduler) and PHP-FPM (www-data). See Provision::storagePermissions().
 *  - everything in storage and bootstrap/cache has the group www-data
 *  - folders have 2770 at least (owner and group rwx, setgid so new files keep the group)
 *  - files can be written by the group
 *  - owners: www-data or the app user; bootstrap/cache folders the app user's
 *  - compiled views are www-data's: Blade touch()es them, which only the owner may
 *  - PHP-FPM creates files with UMask 0007, so they stay group-writable
 */
class Storage extends Check
{
    /** Each problem: what it means, shown with how many paths have it. */
    private const PROBLEMS = [
        'group' => 'not group www-data',
        'dirs' => 'folders without 2770 (group write or setgid missing)',
        'files' => "files the group can't write",
        'owner' => 'owned by someone other than %s or www-data',
        'cache' => 'bootstrap/cache folders not owned by %s',
        'views' => "compiled views not owned by www-data (Blade's touch() fails on them)",
    ];

    /** Laravel's disks make 0755/0700 folders and 0644/0600 files unless told otherwise. */
    public const DISK_HINT = "Laravel's disks save with their own modes: in config/filesystems.php give the local and public disks\n"
        ."  'permissions' => ['file' => ['public' => 0660, 'private' => 0660], 'dir' => ['public' => 0770, 'private' => 0770]],";

    public function name(): string
    {
        return 'storage';
    }

    public function category(): string
    {
        return 'laravel';
    }

    public function applies(Server $server): bool
    {
        return $server->app === 'laravel' && $server->path !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server deploy --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        $path = self::arg((string) $server->path);
        $user = self::arg((string) $server->setting('app.user', 'deploy'));

        return <<<SH
        d={$path}; a={$user}
        [ -d "\$d/current" ] && d="\$d/current"
        for unit in \$(systemctl list-units --type=service --no-legend --plain 'php*-fpm.service' | awk '{print \$1}'); do
          echo "umask.\${unit%.service}=\$(systemctl show -p UMask --value "\$unit")"
        done
        if ! asroot test -d "\$d/storage"; then echo "none=yes"; exit 0; fi
        cd "\$d"
        found() {
          k=\$1; shift
          out=\$(asroot find "\$@" 2>/dev/null || true)
          echo "\$k=\$(printf '%s' "\$out" | grep -c . || true)"
          printf '%s\\n' "\$out" | head -3 | grep . | sed "s|^|\$k.at=|" || true
        }
        found group storage bootstrap/cache ! -group www-data
        found dirs storage bootstrap/cache -type d ! -perm -2770
        found files storage bootstrap/cache -type f ! -perm -0060
        found owner storage bootstrap/cache ! -user www-data ! -user "\$a"
        found cache bootstrap/cache -type d ! -user "\$a"
        found views storage/framework/views -type f ! -name .gitignore ! -user www-data
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip("can't look at storage without sudo");
        }
        $p = $output->pairs();
        if (($p['none'] ?? '') === 'yes') {
            return Result::skip('no app deployed yet');
        }
        $user = (string) $server->setting('app.user', 'deploy');
        $deploy = "Fix: composer server deploy --server={$server->name}  (puts owners and modes right)";

        $results = [];
        foreach (self::PROBLEMS as $key => $what) {
            $count = (int) ($p[$key] ?? 0);
            if ($count === 0) {
                continue;
            }
            $at = array_map(fn ($l) => substr($l, strlen("{$key}.at=")), array_filter($output->lines(), fn ($l) => str_starts_with($l, "{$key}.at=")));
            // Under storage/app, PHP made them through a disk with Laravel's own modes: a deploy
            // only puts them right until the next upload.
            $disk = in_array($key, ['dirs', 'files'], true) && $at !== [] && array_filter($at, fn ($a) => str_starts_with($a, 'storage/app/')) === $at;
            $results[] = Result::fail("{$count} ".sprintf($what, $user).': '.implode(', ', $at).($count > count($at) ? ', …' : ''))
                ->withHint($disk ? self::DISK_HINT."\n".$deploy : $deploy);
        }

        foreach ($p as $key => $umask) {
            if (str_starts_with($key, 'umask.') && $umask !== '0007') {
                $results[] = Result::warn(substr($key, 6)." creates files only it can write (UMask {$umask}): {$user} can't write PHP's logs and caches")
                    ->withHint("Run: composer server setup --server={$server->name}");
            }
        }

        return Result::worst($results, "storage www-data, bootstrap/cache {$user}, all group-writable for both");
    }
}
