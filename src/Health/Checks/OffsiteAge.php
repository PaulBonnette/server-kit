<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Offsite;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * A copy of the backups is somewhere else (SFTP or S3/Spaces), and the newest is younger than backups.max_age
 * (26 hours). Fails until one is set up; `'offsite' => 'host'` in config/server-kit.php says the host's own backups are the copy.
 */
class OffsiteAge extends Check
{
    public function name(): string { return 'offsite'; }

    public function category(): string { return 'backup'; }

    public function advice(Server $server): ?string
    {
        return "composer server backups --server={$server->name} sets up copies on an SFTP server or S3/Spaces, and sends the first one.";
    }

    public function command(Server $server): ?string
    {
        $env = self::arg(Offsite::envFile($server));
        $script = self::arg(Offsite::script($server));
        $unit = self::arg(Offsite::unit($server));
        $user = self::arg(\PaulBonnette\ServerKit\Setup\Provision::appUser($server));

        return <<<SH
        echo "now=\$(date +%s)"
        if ! asroot test -f {$env}; then echo "state=none"; exit 0; fi
        echo "state=set"
        echo "timer=\$(systemctl is-active {$unit}.timer 2>&1 | head -1)"
        echo "last=\$(systemctl show {$unit}.service -p Result --value 2>&1 | head -1)"
        echo "json=\$(asroot runuser -u {$user} -- {$script} list 2>&1 | tr -d '\\n' | head -c 200000)"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (Backups::settings($server) === null) {
            return Result::skip('set up backups first: nothing to copy yet');
        }
        $p = $output->pairs();

        if (($p['state'] ?? 'none') === 'none') {
            if (Offsite::mode($server) === 'host') {
                return Result::warn("no offsite copy: you rely on your host's own backups ('offsite' => 'host')")
                    ->withHint("Check that they are on, and that you have restored one: they are the only copy if this server is lost.\nOr have your own copy: composer server backups --server={$server->name}");
            }

            return Result::fail('the backups are only on this server: losing it loses them')
                ->withHint("composer server backups --server={$server->name} sets up copies on an SFTP server or S3/Spaces.\n"
                    ."Or, if your host's own backups are the copy: 'offsite' => 'host' in config/server-kit.php");
        }

        $by = "composer server run --server={$server->name} -- sudo journalctl -u ".Offsite::unit($server).' -n 30';
        if (($p['timer'] ?? '') !== 'active') {
            return Result::fail('the nightly copy is not scheduled')->withHint("composer server backups --server={$server->name} puts it back.");
        }

        $files = json_decode($p['json'] ?? '', true);
        if (! is_array($files)) {
            return Result::fail("can't read the offsite copies: ".substr($p['json'] ?? 'no answer', 0, 160))
                ->withHint("See why: {$by}\nOften the key or password was changed or removed: composer server backups --server={$server->name}");
        }
        if ($files === []) {
            return Result::fail('nothing has been copied offsite yet')
                ->withHint("See why: {$by}\nSend one now: composer server run --server={$server->name} -- sudo systemctl start ".Offsite::unit($server));
        }

        usort($files, fn ($a, $b) => strcmp((string) ($b['ModTime'] ?? ''), (string) ($a['ModTime'] ?? '')));
        $newest = $files[0];
        $age = (int) ($p['now'] ?? time()) - (int) strtotime((string) ($newest['ModTime'] ?? ''));
        $maxAge = (string) (Backups::settings($server)['max_age'] ?? '26 hours');
        $mb = round(((int) ($newest['Size'] ?? 0)) / 1048576, 1);
        $name = (string) ($newest['Path'] ?? '');

        if ((int) ($newest['Size'] ?? 0) === 0) {
            return Result::fail("the newest offsite copy is empty: {$name}");
        }
        if ($age > self::seconds($maxAge)) {
            return Result::fail('the newest offsite copy is from '.self::ago($age)." (limit {$maxAge})", [$name])
                ->withHint("See why: {$by}");
        }

        return Result::ok('newest '.self::ago($age)." ({$mb} MB, ".count($files).' files)', [$name]);
    }
}
