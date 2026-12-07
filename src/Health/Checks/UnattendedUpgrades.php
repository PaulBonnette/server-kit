<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** Automatic security updates are installed, switched on and actually running. */
class UnattendedUpgrades extends Check
{
    public function name(): string { return 'auto-updates'; }

    public function category(): string { return 'security'; }

    public function group(): string { return 'updates'; }

    public function applies(Server $server): bool
    {
        return (bool) $server->setting('security.unattended_upgrades', true);
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        echo "installed=$(dpkg-query -W -f='${Status}' unattended-upgrades 2>/dev/null | grep -c 'ok installed')"
        echo "periodic=$(apt-config dump APT::Periodic::Unattended-Upgrade 2>/dev/null | grep -o '"[0-9]*"' | tr -d '"')"
        echo "timer=$(bus systemctl is-active apt-daily-upgrade.timer 2>/dev/null)"
        echo "lastrun=$(stat -c %Y /var/log/unattended-upgrades/unattended-upgrades.log 2>/dev/null || echo 0)"
        echo "now=$(date +%s)"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();

        if (($p['installed'] ?? '0') !== '1') {
            return Result::fail('unattended-upgrades is not installed');
        }
        if (($p['periodic'] ?? '0') === '0' || ($p['periodic'] ?? '') === '') {
            return Result::fail('unattended-upgrades is installed but switched off (APT::Periodic::Unattended-Upgrade)');
        }
        if (($p['timer'] ?? '') !== 'active') {
            return Result::fail('apt-daily-upgrade.timer is not active');
        }

        $last = (int) ($p['lastrun'] ?? 0);
        if ($last > 0) {
            $age = (int) $p['now'] - $last;

            return $age > 3 * 86400
                ? Result::warn('switched on, but last ran '.self::ago($age))
                : Result::ok('on, last ran '.self::ago($age));
        }

        return Result::ok('on');
    }
}
