<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\LoginAlerts;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * A message on your phone when certain users log in over SSH
 * (security.login_alerts: 'always' or 'first-time'), through ntfy.
 */
class AlertsCommand extends Command
{
    use NtfyTopic;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:alerts
        {servers?* : Shortcut for --server (names or tags)}
        {--server=* : Server names or tags, repeatable or comma-separated (default: all)}
        {--off : Take the login alerts off the servers}
        {--test : Only send a test message from each server, with the alerts it has (changes nothing)}
        {--yes : Don\'t ask}';

    protected $description = 'A message on your phone (ntfy) when certain users log in over SSH';

    public function handle(ServerRepository $repository, Ssh $ssh): int
    {
        Warning::show($this);

        if ($this->option('test')) {
            return $this->test($repository->select($this->targets('servers')), $ssh);
        }

        if (! $this->input->isInteractive() && ! $this->option('yes')) {
            $this->components->error('This changes the servers: run it in a terminal, or pass --yes to skip the questions.');

            return self::FAILURE;
        }

        $servers = $repository->select($this->targets('servers'));
        if ($servers === []) {
            $this->components->warn('No servers matched.');

            return self::FAILURE;
        }

        if ($this->option('off')) {
            return $this->off($servers, $ssh);
        }

        $topic = $this->ntfyTopic(reset($servers), (bool) $this->option('yes'));
        if ($topic === null) {
            return self::FAILURE;
        }

        $failed = false;
        foreach ($servers as $server) {
            $failed = ! $this->install($server, $topic, $ssh) || $failed;
        }

        $this->newLine();
        $this->line('Messages go to the ntfy topic in SERVER_KIT_NTFY_TOPIC. No test message on your phone?');
        $this->subscribeTo(reset($servers), $topic);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function install(Server $server, string $topic, Ssh $ssh): bool
    {
        $users = LoginAlerts::users($server);
        $this->newLine();
        if (! LoginAlerts::wanted($server)) {
            $this->line("<options=bold>{$server->name}</>: nothing in security.login_alerts or failed_login_alerts, so nothing to install (--off takes alerts off).");

            return true;
        }

        $this->line("<options=bold>{$server->name}</>: a message when");
        foreach ($users as $user => $mode) {
            $this->line("  • <options=bold>{$user}</> logs in".($mode === 'always' ? ', every time' : ' from an address it never logged in from before'));
        }
        if (LoginAlerts::failedLogins($server)) {
            $this->line('  • an SSH login <options=bold>fails</> (one message per address an hour)');
        }
        if ($server->user !== null && ($users[$server->user] ?? null) === 'always') {
            $this->line("  <fg=gray>server-kit logs in as {$server->user} too, so its own commands send a message: expected. Logins close together are one message (notify.quiet_minutes).</>");
        }
        if (! $this->option('yes') && ! $this->confirm("Install on {$server->name}?", true)) {
            return true;
        }

        return $this->remote($ssh, $server, LoginAlerts::install($server, $topic), timeout: 300) !== null;
    }

    /**
     * A test message from each server, sent the way its alerts send theirs: same
     * settings, same ntfy address and topic. Proves the server can reach you.
     *
     * @param  array<string, Server>  $servers
     */
    private function test(array $servers, Ssh $ssh): int
    {
        if ($servers === []) {
            $this->components->warn('No servers matched.');

            return self::FAILURE;
        }
        $failed = false;
        foreach ($servers as $server) {
            $this->line("<options=bold>▸ {$server->name}</>");
            $sent = $this->remote($ssh, $server, LoginAlerts::test()) !== null;
            $failed = ! $sent || $failed;
            if ($sent && LoginAlerts::failedLogins($server)) {
                $failed = ! $this->failedLoginTest($server, $ssh) || $failed;
            }
        }
        $this->newLine();
        $this->line($failed
            ? 'Fix what failed above, or install the alerts: composer server alerts'
            : "On your phone now, per server: the test message, and a 'Failed login' message from the deliberate failed login. If not, check the topic you're subscribed to in the ntfy app (SERVER_KIT_NTFY_TOPIC).");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * A deliberate failed login, as a user that doesn't exist and with no way to
     * authenticate, then a wait until fail2ban counts it. Proves fail2ban reads
     * SSH's log and the failed-login message goes out. It counts as one of the
     * failures the sshd jail bans after, unless this address is never banned.
     */
    private function failedLoginTest(Server $server, Ssh $ssh): bool
    {
        $before = $this->remote($ssh, $server, LoginAlerts::failedLoginBefore());
        if ($before === null) {
            return false;
        }

        $nobody = $ssh->withOptions([
            'ControlMaster' => 'no', 'ControlPath' => 'none', 'BatchMode' => 'yes',
            'PubkeyAuthentication' => 'no', 'PasswordAuthentication' => 'no', 'KbdInteractiveAuthentication' => 'no',
            'GSSAPIAuthentication' => 'no', 'HostbasedAuthentication' => 'no',
        ]);
        $login = $nobody->script($server->withUser(LoginAlerts::CHECK_USER)->withIdentity(null), 'true', 30);
        $login->run();
        if ($login->getExitCode() === 0) {
            $this->components->error('The deliberate failed login as '.LoginAlerts::CHECK_USER.' worked: that user exists and can log in without a key or password. Look into it.');

            return false;
        }
        $this->line('  <fg=green>✓</> deliberate failed login as '.LoginAlerts::CHECK_USER.' (a user that doesn\'t exist)');

        return $this->remote($ssh, $server, LoginAlerts::failedLoginAfter((int) (self::pairs($before)['total'] ?? 0)), timeout: 60) !== null;
    }

    /** @param  array<string, Server>  $servers */
    private function off(array $servers, Ssh $ssh): int
    {
        if (! $this->option('yes') && ! $this->confirm('Take the login alerts off '.implode(', ', array_keys($servers)).'?', false)) {
            return self::FAILURE;
        }
        $failed = false;
        foreach ($servers as $server) {
            $this->line("<options=bold>▸ {$server->name}</>");
            $failed = $this->remote($ssh, $server, LoginAlerts::remove()) === null || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
