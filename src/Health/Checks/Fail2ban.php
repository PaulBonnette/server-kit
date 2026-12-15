<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\LoginAlerts;

/**
 * fail2ban runs, with its sshd jail (the one that bans repeated SSH failures),
 * and what each jail has seen: failures and bans since fail2ban started.
 */
class Fail2ban extends Check
{
    public function name(): string { return 'fail2ban'; }

    public function category(): string { return 'security'; }

    public function applies(Server $server): bool
    {
        return (bool) $server->setting('security.fail2ban', true);
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        echo "state=$(bus systemctl is-active fail2ban 2>/dev/null)"
        list=$(asroot fail2ban-client status 2>&1)
        printf '%s\n' "$list" | sed -n "s/.*Jail list:[[:space:]]*/jails=/p; /sudo:/p"
        for j in $(printf '%s\n' "$list" | sed -n 's/.*Jail list:[[:space:]]*//p' | tr ',' ' '); do
          asroot fail2ban-client status "$j" 2>/dev/null | awk -v j="$j" -F':[[:space:]]*' '
            /Currently failed/ {cf = $2} /Total failed/ {tf = $2} /Currently banned/ {cb = $2} /Total banned/ {tb = $2}
            END {print "jail_" j "=" cf + 0 " " tf + 0 " " cb + 0 " " tb + 0}'
        done
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        if (($p['state'] ?? '') !== 'active') {
            return Result::fail('fail2ban is not running ('.(($p['state'] ?? '') ?: 'not installed').')')
                ->withHint("composer server setup --server={$server->name}");
        }
        if ($output->needsSudo()) {
            return Result::skip('running, but no admin login yet to see its jails')
                ->withHint("Run: composer server setup --server={$server->name}");
        }

        $jails = array_values(array_filter(array_map('trim', explode(',', $p['jails'] ?? ''))));
        $details = [];
        $bannedNow = 0;
        foreach ($jails as $jail) {
            [$failingNow, $failed, $banned, $bans] = array_map('intval', array_pad(explode(' ', $p["jail_{$jail}"] ?? ''), 4, 0));
            if ($jail === LoginAlerts::JAIL) {
                $details[] = "{$jail}: {$failed} failed login(s) since fail2ban started, {$bans} message(s) sent";

                continue;
            }
            $bannedNow += $banned;
            $details[] = "{$jail}: {$banned} banned now, {$failingNow} failing now; since fail2ban started {$failed} failure(s), {$bans} ban(s)";
        }

        if (! in_array('sshd', $jails, true)) {
            return Result::fail('running, but without its sshd jail: repeated SSH failures are not banned', $details)
                ->withHint("composer server setup --server={$server->name}");
        }

        return Result::ok('running, jails: '.implode(', ', $jails).($bannedNow > 0 ? "; {$bannedNow} address(es) banned now" : ''), $details);
    }
}
