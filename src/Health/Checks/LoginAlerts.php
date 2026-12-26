<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\LoginAlerts as Alerts;

/**
 * The login alerts in security.login_alerts are installed, for the same
 * users and with the same modes as the config says, and so is the
 * failed-login jail when security.failed_login_alerts is on. And the server
 * can reach ntfy: its health address, so no message is sent.
 */
class LoginAlerts extends Check
{
    public function name(): string
    {
        return 'login-alerts';
    }

    public function category(): string
    {
        return 'security';
    }

    public function applies(Server $server): bool
    {
        return Alerts::wanted($server);
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server alerts --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return Alerts::status();
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet')
                ->withHint("Run: composer server setup --server={$server->name}");
        }

        $fix = "composer server alerts --server={$server->name}";
        $p = $output->pairs();
        $users = Alerts::users($server);
        $failed = Alerts::failedLogins($server);

        if (($p['topic'] ?? '') !== 'yes') {
            return Result::warn('not installed: nobody is told when '.Alerts::describe($server))->withHint($fix);
        }
        if (($p['reach'] ?? 'ok') !== 'ok') {
            return Result::fail("can't reach ntfy (".($p['url'] ?? 'ntfy').'): no alert would get through', [$p['reach']])
                ->withHint("Check the server's outgoing connections and DNS: composer server run --server={$server->name} -- curl -sS ".($p['url'] ?? 'https://ntfy.sh').'/v1/health');
        }
        if ($users !== [] && ($p['pam'] ?? '') !== 'yes') {
            return Result::warn('not installed: nobody is told when '.implode(' or ', array_keys($users)).' log in')->withHint($fix);
        }
        if ($users !== [] && ($p['usepam'] ?? 'yes') !== 'yes') {
            return Result::fail('installed, but sshd has UsePAM off, so it never runs');
        }
        if ($failed && ($p['failed'] ?? '') !== 'yes') {
            return Result::warn('failed logins send no message (fail2ban jail '.Alerts::JAIL.' not running)')->withHint($fix);
        }

        $want = $users;
        $have = [];
        foreach (['always' => 'always', 'first' => 'first-time'] as $key => $mode) {
            foreach (preg_split('/\s+/', trim($p[$key] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $user) {
                $have[$user] = $mode;
            }
        }
        ksort($want);
        ksort($have);
        if ($want !== $have) {
            $describe = fn (array $users) => $users === [] ? 'nobody' : implode(', ', array_map(fn ($u, $m) => "{$u} {$m}", array_keys($users), $users));

            return Result::warn('differs from the config', ['server: '.$describe($have), 'config: '.$describe($want)])->withHint($fix);
        }

        $parts = array_map(fn ($u, $m) => "{$u} ({$m})", array_keys($users), $users);
        if ($failed) {
            $parts[] = 'failed logins';
        }

        return Result::ok(implode(', ', $parts).(($p['reach'] ?? '') === 'ok' ? '; reaches ntfy' : ''));
    }
}
