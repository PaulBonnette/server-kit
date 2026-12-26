<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Offsite;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * spatie/laravel-backup copies each backup to an offsite disk (SFTP, or S3 and S3-compatible storage such as Spaces),
 * and the newest copy there is under 26 hours old. Fails until one is set up; `'offsite' => 'host'` in
 * config/server-kit.php says the host's own backups are the copy.
 */
class OffsiteAge extends Check
{
    public function name(): string
    {
        return 'offsite';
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
        return "composer server backups --server={$server->name} --offsite  (sets up copies on an SFTP server or S3/Spaces)";
    }

    public function command(Server $server): ?string
    {
        return Backups::settings($server) === null ? null : "echo \"now=\$(date +%s)\"\n".Offsite::listCommand($server);
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (Backups::settings($server) === null) {
            return Result::skip('set up backups first: nothing to copy yet');
        }
        $p = $output->pairs();

        if (isset($p['failed'])) {
            return Result::fail("couldn't ask the app about its offsite copies: ".($p['failed'] ?: 'no answer'))
                ->withHint("See why: composer server run --server={$server->name} -- sudo -u deploy php artisan about\nOften config/backup.php or the new disks aren't deployed yet: composer server deploy --server={$server->name}");
        }
        $found = json_decode($p['offsite'] ?? '', true);
        if (! is_array($found)) {
            return Result::fail('no answer from the app about its offsite copies');
        }

        if (($found['disks'] ?? []) === []) {
            if (Offsite::mode($server) === 'host') {
                return Result::warn("no offsite copy: you rely on your host's own backups ('offsite' => 'host')")
                    ->withHint("Check that they are on, and that you have restored one: they are the only copy if this server is lost.\nOr have your own copy: composer server backups --server={$server->name} --offsite");
            }

            return Result::fail('the backups are only on this server: losing it loses them')
                ->withHint("composer server backups --server={$server->name} --offsite  (sets up copies on an SFTP server or S3/Spaces)\n"
                    ."Or, if your host's own backups are the copy: 'offsite' => 'host' in config/server-kit.php");
        }
        if (isset($found['error'])) {
            return Result::fail("can't reach the offsite storage: {$found['error']}")
                ->withHint("composer server backups --server={$server->name} --offsite  (asks for the login again)");
        }

        $files = (array) ($found['files'] ?? []);
        if ($files === []) {
            return Result::fail('nothing has been copied offsite yet')
                ->withHint("composer server backups --server={$server->name}  (makes a backup now, and copies it)");
        }

        usort($files, fn ($a, $b) => (int) $b['time'] <=> (int) $a['time']);
        $newest = $files[0];
        $age = (int) ($p['now'] ?? time()) - (int) $newest['time'];
        $mb = round(((int) $newest['size']) / 1048576, 1);

        if ((int) $newest['size'] === 0) {
            return Result::fail("the newest offsite copy is empty: {$newest['path']}");
        }
        if ($age > self::seconds('26 hours')) {
            return Result::fail('the newest offsite copy is from '.self::ago($age).' (limit 26 hours)', [$newest['path']])
                ->withHint("composer server backups --server={$server->name}  (makes a backup now, and shows why the copy fails if it does)");
        }

        return Result::ok('newest '.self::ago($age)." on {$found['disks'][0]} ({$mb} MB, ".count($files).' files)', [$newest['path']]);
    }
}
