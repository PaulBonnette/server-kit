<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

class Fail2ban extends Check
{
    public function name(): string { return 'fail2ban'; }

    public function category(): string { return 'security'; }

    public function applies(Server $server): bool
    {
        return (bool) $server->setting('security.fail2ban', true);
    }

    public function command(Server $server): ?string
    {
        return 'echo "state=$(bus systemctl is-active fail2ban 2>/dev/null)"; asroot fail2ban-client status 2>&1 | sed -n "s/.*Jail list:[[:space:]]*/jails=/p; /sudo:/p"';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        if (($p['state'] ?? '') !== 'active') {
            return Result::fail('fail2ban is not running ('.(($p['state'] ?? '') ?: 'not installed').')');
        }
        if (isset($p['jails']) && $p['jails'] !== '') {
            return Result::ok("running, jails: {$p['jails']}");
        }

        return Result::ok('running');
    }
}
