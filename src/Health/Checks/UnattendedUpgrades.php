<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\UnattendedLog;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Automatic security updates are installed, switched on and actually running:
 * when the last run finished and what it found (from its log, read with sudo).
 */
class UnattendedUpgrades extends Check
{
    public function name(): string { return 'auto-updates'; }

    public function category(): string { return 'security'; }

    public function group(): string { return 'updates'; }

    public function applies(Server $server): bool
    {
        return (bool) $server->setting('security.unattended_upgrades', true);
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        echo "installed=$(dpkg-query -W -f='${Status}' unattended-upgrades 2>/dev/null | grep -c 'ok installed')"
        echo "periodic=$(apt-config dump APT::Periodic::Unattended-Upgrade 2>/dev/null | grep -o '"[0-9]*"' | tr -d '"')"
        echo "timer=$(bus systemctl is-active apt-daily-upgrade.timer 2>/dev/null)"
        echo "now=$(date +%s)"
        SH."\n".UnattendedLog::command();
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();

        if (($p['installed'] ?? '0') !== '1') {
            return Result::fail('unattended-upgrades is not installed')->withHint("Run: composer server setup --server={$server->name}");
        }
        if (($p['periodic'] ?? '0') === '0' || ($p['periodic'] ?? '') === '') {
            return Result::fail('unattended-upgrades is installed but switched off (APT::Periodic::Unattended-Upgrade)')->withHint("Run: composer server setup --server={$server->name}");
        }
        if (($p['timer'] ?? '') !== 'active') {
            return Result::fail('apt-daily-upgrade.timer is not active')->withHint("Run: composer server setup --server={$server->name}");
        }
        if ($output->needsSudo()) {
            return Result::ok("on (can't read its log without sudo)");
        }

        $log = UnattendedLog::fromOutput($output);
        $run = $log->lastFinished();
        if ($run === null) {
            return $log->runs === []
                ? Result::ok('on, no run yet')
                : Result::warn('on, but no run has finished ('.count($log->runs).' started)')->withHint(self::seeLog($server));
        }

        $age = (int) ($p['now'] ?? time()) - $run['start'];
        $said = 'last ran '.self::ago($age).': '.UnattendedLog::describe($run);
        if ($age > 3 * 86400) {
            return Result::warn("on, but {$said}")->withHint(self::seeLog($server));
        }
        if (in_array($run['result'], ['kept', 'error'], true)) {
            return Result::warn("on, {$said}", $run['errors'])->withHint(self::seeLog($server));
        }

        return Result::ok("on, {$said}");
    }

    public static function seeLog(Server $server): string
    {
        return "See what the automatic runs did: composer server run {$server->name} -- 'sudo tail -40 ".UnattendedLog::FILE."'";
    }
}
