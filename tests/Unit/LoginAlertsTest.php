<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Console\EnvFile;
use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Setup\LoginAlerts;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class LoginAlertsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/server-kit-login-alert-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_users_and_modes_come_from_the_config(): void
    {
        $this->assertSame(['root' => 'always', 'admin' => 'always'], LoginAlerts::users($this->server()));
        $this->assertSame(600, LoginAlerts::quietSeconds($this->server()));
        $this->assertSame(['root' => 'always'], LoginAlerts::users($this->server([], ['security.login_alerts' => ['root' => 'always', 'admin' => false]])));
        $this->assertSame([], LoginAlerts::users($this->server([], ['security.login_alerts' => []])));
    }

    public function test_bad_modes_and_names_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LoginAlerts::users($this->server([], ['security.login_alerts' => ['admin' => 'sometimes']]));
    }

    public function test_topic_and_url(): void
    {
        $this->assertNull(LoginAlerts::topic($this->server([], ['notify.topic' => null])));
        $this->assertSame('abc-123_x', LoginAlerts::topic($this->server([], ['notify.topic' => 'abc-123_x'])));
        $this->assertSame('https://ntfy.example.com/sub', LoginAlerts::url($this->server([], ['notify.url' => 'https://ntfy.example.com/sub/'])));
        $this->assertMatchesRegularExpression('/^server-kit-[0-9a-f]{24}$/', LoginAlerts::newTopic());
        $this->assertTrue(LoginAlerts::validTopic(LoginAlerts::newTopic()));

        $this->expectException(InvalidArgumentException::class);
        LoginAlerts::topic($this->server([], ['notify.topic' => "x'; rm -rf /"]));
    }

    public function test_install_and_remove_scripts_are_valid_shell(): void
    {
        $server = $this->server([], ['notify.topic' => 'topic']);
        foreach ([LoginAlerts::install($server, 'topic'), LoginAlerts::remove(), LoginAlerts::status()] as $script) {
            $process = new Process(['bash', '-n']);
            $process->setInput($script);
            $process->run();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        }

        $install = LoginAlerts::install($server, 'topic');
        $this->assertStringContainsString('session optional pam_exec.so quiet', $install);
        $this->assertStringContainsString("ALWAYS='\\''root admin'\\''", $install);
        $this->assertStringContainsString("QUIET=600", $install);
        $this->assertStringContainsString("first='  '", $install);
        $this->assertStringContainsString("first=' admin '", LoginAlerts::install($this->server([], ['security.login_alerts' => ['admin' => 'first-time']]), 'topic'));
    }

    /** Runs the real login script, with its files in a temporary folder and curl replaced by a recorder. */
    private function login(string $user, string $from, array $users, int $quiet = 600): ?string
    {
        $conf = "{$this->dir}/login-alert.conf";
        $always = implode(' ', array_keys(array_filter($users, fn ($m) => $m === 'always')));
        $first = implode(' ', array_keys(array_filter($users, fn ($m) => $m === 'first-time')));
        file_put_contents($conf, "NAME='web'\nNTFY_URL='https://ntfy.example'\nNTFY_TOPIC='topic'\nALWAYS='{$always}'\nFIRST_TIME='{$first}'\nQUIET={$quiet}\n");

        $script = str_replace(
            [LoginAlerts::CONF, LoginAlerts::SEEN],
            [$conf, "{$this->dir}/seen"],
            (string) file_get_contents(__DIR__.'/../../resources/login-alert.sh'),
        );
        file_put_contents("{$this->dir}/login-alert", $script);
        is_dir("{$this->dir}/bin") || mkdir("{$this->dir}/bin");
        $sent = "{$this->dir}/sent";
        @unlink($sent);
        file_put_contents("{$this->dir}/bin/curl", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > {$sent}.tmp && mv {$sent}.tmp {$sent}\n");
        chmod("{$this->dir}/bin/curl", 0755);

        $process = new Process(['sh', "{$this->dir}/login-alert"], null, [
            'PAM_TYPE' => 'open_session', 'PAM_USER' => $user, 'PAM_RHOST' => $from,
            'PATH' => "{$this->dir}/bin:".getenv('PATH'),
        ]);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        // curl runs in the background.
        for ($i = 0; $i < 50 && ! is_file($sent); $i++) {
            usleep(20000);
        }

        return is_file($sent) ? (string) file_get_contents($sent) : null;
    }

    public function test_always_sends_once_per_run_of_logins_and_root_is_urgent(): void
    {
        $users = ['root' => 'always', 'admin' => 'always'];

        $sent = $this->login('root', '198.51.100.7', $users);
        $this->assertStringContainsString('Priority: urgent', (string) $sent);
        $this->assertStringContainsString('root logged in to web', (string) $sent);
        $this->assertStringContainsString('https://ntfy.example/topic', (string) $sent);

        $admin = $this->login('admin', '198.51.100.7', $users);
        $this->assertStringContainsString('Priority: high', (string) $admin);
        $this->assertNull($this->login('admin', '198.51.100.7', $users), 'a deploy logs in many times: one message');
        $this->assertNotNull($this->login('admin', '203.0.113.50', $users), 'another address');
        $this->assertNotNull($this->login('admin', '203.0.113.50', $users, quiet: 0), 'quiet_minutes 0: every login');
    }

    public function test_first_time_sends_once_per_address(): void
    {
        $users = ['admin' => 'first-time'];

        $this->assertStringContainsString('from a new address', (string) $this->login('admin', '198.51.100.7', $users));
        $this->assertNull($this->login('admin', '198.51.100.7', $users), 'known address');
        $this->assertNotNull($this->login('admin', '203.0.113.50', $users), 'another address');
    }

    public function test_first_time_counts_an_ipv6_network_once(): void
    {
        if ((new Process(['python3', '--version']))->run() !== 0) {
            $this->markTestSkipped('python3 is not installed');
        }
        $users = ['admin' => 'first-time'];

        $this->assertNotNull($this->login('admin', '2001:db8:1:2::abcd', $users));
        $this->assertNull($this->login('admin', '2001:db8:1:2:aaaa:bbbb:cccc:dddd', $users), 'same /64');
        $this->assertNotNull($this->login('admin', '2001:db8:1:3::1', $users), 'another /64');
    }

    public function test_other_users_and_closing_sessions_send_nothing(): void
    {
        $this->assertNull($this->login('deploy', '198.51.100.7', ['root' => 'always']));
    }

    public function test_failed_logins_use_fail2bans_sshd_filter_and_block_nothing(): void
    {
        $this->assertTrue(LoginAlerts::failedLogins($this->server()));
        $this->assertFalse(LoginAlerts::failedLogins($this->server([], ['security.failed_login_alerts' => false])));
        $this->assertFalse(LoginAlerts::failedLogins($this->server([], ['security.fail2ban' => false])), 'needs fail2ban');
        $this->assertSame('root logs in, admin logs in, an SSH login fails', LoginAlerts::describe($this->server()));

        $jail = LoginAlerts::jail();
        foreach (["[server-kit-failed-login]\n", "filter = sshd\n", "maxretry = 1\n", "bantime = 1h\n", "action = server-kit-ntfy", '_COMM=sshd-session'] as $line) {
            $this->assertStringContainsString($line, $jail);
        }
        $action = LoginAlerts::action();
        $this->assertStringContainsString('actionban = '.LoginAlerts::FAILED_SCRIPT." <ip> <failures>\n", $action);
        $this->assertStringContainsString("norestored = 1\n", $action);
        $this->assertDoesNotMatchRegularExpression('/iptables|nftables|ufw/', $jail.$action, 'blocks nothing');

        $install = LoginAlerts::install($this->server(), 'topic');
        $this->assertStringContainsString("if [ yes = yes ]; then\n  if ! command -v fail2ban-client", $install);
        $off = LoginAlerts::install($this->server([], ['security.failed_login_alerts' => false]), 'topic');
        $this->assertStringContainsString("if [ no = yes ]; then\n  if ! command -v fail2ban-client", $off);
    }

    public function test_a_repeat_install_sends_a_test_message_only_when_something_changed(): void
    {
        $quiet = LoginAlerts::install($this->server(), 'topic', alwaysTest: false);
        $this->assertStringContainsString('if [ $changed = no ] && [ no = no ]; then', $quiet);
        $this->assertStringContainsString('login alerts already in place, nothing changed', $quiet);
        $this->assertStringContainsString('if [ $changed = no ] && [ yes = no ]; then', LoginAlerts::install($this->server(), 'topic'), 'composer server alerts always tests');

        foreach ([$quiet, LoginAlerts::install($this->server(), 'topic')] as $script) {
            $check = new \Symfony\Component\Process\Process(['bash', '-n']);
            $check->setInput($script);
            $check->run();
            $this->assertTrue($check->isSuccessful(), $check->getErrorOutput());
        }
    }

    /** Runs the real failed-login script with journalctl and curl replaced. */
    private function failedLogin(string $ip, string $journal): ?string
    {
        $conf = "{$this->dir}/login-alert.conf";
        file_put_contents($conf, "NAME='web'\nNTFY_URL='https://ntfy.example'\nNTFY_TOPIC='topic'\n");
        file_put_contents("{$this->dir}/failed-login-alert", str_replace(LoginAlerts::CONF, $conf, (string) file_get_contents(__DIR__.'/../../resources/failed-login-alert.sh')));
        is_dir("{$this->dir}/bin") || mkdir("{$this->dir}/bin");
        file_put_contents("{$this->dir}/journal", $journal);
        file_put_contents("{$this->dir}/bin/journalctl", "#!/bin/sh\ncat {$this->dir}/journal\n");
        $sent = "{$this->dir}/sent";
        @unlink($sent);
        file_put_contents("{$this->dir}/bin/curl", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > {$sent}\n");
        chmod("{$this->dir}/bin/journalctl", 0755);
        chmod("{$this->dir}/bin/curl", 0755);

        $process = new Process(['sh', "{$this->dir}/failed-login-alert", $ip, '1'], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return is_file($sent) ? (string) file_get_contents($sent) : null;
    }

    public function test_failed_login_message_says_what_happened(): void
    {
        $journal = "Accepted publickey for admin from 198.51.100.7 port 50000 ssh2\n"
            ."Connection closed by authenticating user admin 203.0.113.50 port 41000 [preauth]\n"
            ."Connection closed by authenticating user deploy 198.51.100.99 port 41001 [preauth]\n";
        $sent = (string) $this->failedLogin('203.0.113.50', $journal);
        $this->assertStringContainsString('Title: Failed login on web', $sent);
        $this->assertStringContainsString('Priority: high', $sent);
        $this->assertStringContainsString('authenticating user admin 203.0.113.50', $sent);
        $this->assertStringNotContainsString('198.51.100', $sent, 'only the lines about that address');

        $root = (string) $this->failedLogin('203.0.113.51', "ROOT LOGIN REFUSED FROM 203.0.113.51 port 5000\n");
        $this->assertStringContainsString('Title: Failed login as root on web', $root);
        $this->assertStringContainsString('Priority: urgent', $root);

        $this->assertNull($this->failedLogin('203.0.113.5; rm -rf /', ''), 'not an address: nothing');
    }

    /** Runs LoginAlerts::test() here, without sudo, with its settings in a temporary file and curl replaced. */
    private function sendTest(?string $conf): Process
    {
        $file = "{$this->dir}/test.conf";
        @unlink($file);
        if ($conf !== null) {
            file_put_contents($file, $conf);
        }
        is_dir("{$this->dir}/bin") || mkdir("{$this->dir}/bin");
        file_put_contents("{$this->dir}/bin/curl", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > {$this->dir}/sent\n");
        chmod("{$this->dir}/bin/curl", 0755);
        @unlink("{$this->dir}/sent");

        $script = str_replace([LoginAlerts::CONF, 'sudo -n "$@"'], [$file, '"$@"'], LoginAlerts::test());
        $process = new Process(['bash', '-c', $script], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $process->run();

        return $process;
    }

    public function test_a_test_message_uses_the_servers_own_settings(): void
    {
        $ok = $this->sendTest("NAME='web'\nNTFY_URL='https://ntfy.example'\nNTFY_TOPIC='topic'\n");
        $this->assertSame(0, $ok->getExitCode(), $ok->getOutput().$ok->getErrorOutput());
        $this->assertStringContainsString('step=test message sent', $ok->getOutput());
        $sent = (string) file_get_contents("{$this->dir}/sent");
        $this->assertStringContainsString('Title: Test from web', $sent);
        $this->assertStringContainsString('https://ntfy.example/topic', $sent);

        $missing = $this->sendTest(null);
        $this->assertStringContainsString('error=no login alerts on this server', $missing->getOutput());

        $noTopic = $this->sendTest("NAME='web'\nNTFY_URL='https://ntfy.example'\nNTFY_TOPIC=''\n");
        $this->assertStringContainsString("error=the test message wasn't sent: no ntfy topic", $noTopic->getOutput());
        $this->assertFileDoesNotExist("{$this->dir}/sent");
    }

    public function test_fail2ban_check_needs_the_sshd_jail_and_shows_counts(): void
    {
        $check = new Checks\Fail2ban;
        $server = $this->server();

        $ok = $check->evaluate($server, new Output("state=active\njails=server-kit-failed-login, sshd\njail_server-kit-failed-login=0 4 1 2\njail_sshd=1 7 1 3"));
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertSame('running, jails: server-kit-failed-login, sshd; 1 address(es) banned now', $ok->message);
        $this->assertSame([
            'server-kit-failed-login: 4 failed login(s) since fail2ban started, 2 message(s) sent',
            'sshd: 1 banned now, 1 failing now; since fail2ban started 7 failure(s), 3 ban(s)',
        ], $ok->details);

        $this->assertSame('running, jails: sshd', $check->evaluate($server, new Output("state=active\njails=sshd\njail_sshd=0 0 0 0"))->message);

        $noSshd = $check->evaluate($server, new Output("state=active\njails=server-kit-failed-login\njail_server-kit-failed-login=0 0 0 0"));
        $this->assertSame(Status::Fail, $noSshd->status);
        $this->assertStringContainsString('without its sshd jail', $noSshd->message);

        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('state=inactive'))->status);
        $this->assertSame(Status::Skip, $check->evaluate($server, new Output("state=active\nsudo: a password is required"))->status);

        $process = new Process(['bash', '-n']);
        $process->setInput($check->command($server));
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    public function test_your_own_addresses_are_never_banned(): void
    {
        $base = \PaulBonnette\ServerKit\Setup\Provision::base(false, ['198.51.100.7', '203.0.113.0/24', '2001:db8::/32', "x'; rm -rf /"]);
        $this->assertStringContainsString("[sshd]\nenabled = true\nbackend = systemd\n", $base);
        $this->assertStringContainsString("ignoreip = 127.0.0.1/8 ::1 198.51.100.7 203.0.113.0/24 2001:db8::/32\n", $base);
        $this->assertStringNotContainsString('rm -rf', $base);
        $this->assertStringContainsString("ignoreip = 127.0.0.1/8 ::1\n", \PaulBonnette\ServerKit\Setup\Provision::base());
        $this->assertStringNotContainsString('ignoreip', LoginAlerts::jail(), 'failed-login alerts still fire for your addresses');
    }

    public function test_live_failed_login_scripts(): void
    {
        foreach ([LoginAlerts::failedLoginBefore(), LoginAlerts::failedLoginAfter(3)] as $script) {
            $process = new Process(['bash', '-n']);
            $process->setInput($script);
            $process->run();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        }
        $this->assertStringContainsString('unbanip', LoginAlerts::failedLoginBefore());
        $this->assertStringContainsString('-gt 3 ]', LoginAlerts::failedLoginAfter(3));
        $this->assertStringContainsString('unbanip', LoginAlerts::failedLoginAfter(3), 'the address is let go again after the test');
    }

    public function test_health_check(): void
    {
        $check = new Checks\LoginAlerts;
        $server = $this->server([], ['security.login_alerts' => ['root' => 'always', 'admin' => 'first-time']]);

        $ok = $check->evaluate($server, new Output("pam=yes\nalways=root\nfirst=admin\ntopic=yes\nreach=ok\nusepam=yes\nfailed=yes"));
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertSame('root (always), admin (first-time), failed logins; reaches ntfy', $ok->message);

        $cut = $check->evaluate($server, new Output("pam=yes\nalways=root\nfirst=admin\ntopic=yes\nreach=curl: (6) Could not resolve host: ntfy.sh\nurl=https://ntfy.sh\nusepam=yes\nfailed=yes"));
        $this->assertSame(Status::Fail, $cut->status);
        $this->assertSame("can't reach ntfy (https://ntfy.sh): no alert would get through", $cut->message);
        $this->assertSame(['curl: (6) Could not resolve host: ntfy.sh'], $cut->details);

        $noJail = $check->evaluate($server, new Output("pam=yes\nalways=root\nfirst=admin\ntopic=yes\nusepam=yes\nfailed=no"));
        $this->assertSame(Status::Warn, $noJail->status);
        $this->assertStringContainsString('failed logins send no message', $noJail->message);

        $onlyFailed = $this->server([], ['security.login_alerts' => []]);
        $this->assertTrue($check->applies($onlyFailed));
        $this->assertSame(Status::Ok, $check->evaluate($onlyFailed, new Output("pam=no\ntopic=yes\nfailed=yes"))->status);

        $this->assertSame(Status::Warn, $check->evaluate($server, new Output("pam=no\nusepam=yes"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("pam=yes\nalways=root\nfirst=admin\ntopic=yes\nusepam=no\nfailed=yes"))->status);

        $differs = $check->evaluate($server, new Output("pam=yes\nalways=root admin\nfirst=\ntopic=yes\nusepam=yes\nfailed=yes"));
        $this->assertSame(Status::Warn, $differs->status);
        $this->assertSame(['server: admin always, root always', 'config: admin first-time, root always'], $differs->details);

        $this->assertSame(Status::Skip, $check->evaluate($server, new Output('sudo: a password is required'))->status);
        $this->assertFalse($check->applies($this->server([], ['security.login_alerts' => [], 'security.failed_login_alerts' => false])));
    }

    public function test_topic_goes_into_env_after_ssh_from(): void
    {
        $env = "APP_NAME=x\nSERVER_KIT_SSH_FROM=198.51.100.7\nSERVER_KIT_1_ALIAS=web\n";
        $updated = EnvFile::setGlobal($env, 'NTFY_TOPIC', 'abc', '# comment');

        $this->assertStringContainsString("SERVER_KIT_SSH_FROM=198.51.100.7\n# comment\nSERVER_KIT_NTFY_TOPIC=abc\n", $updated);
        $this->assertStringContainsString("SERVER_KIT_NTFY_TOPIC=def\n", EnvFile::setGlobal($updated, 'NTFY_TOPIC', 'def', '# comment'));
        $this->assertSame(1, substr_count(EnvFile::setGlobal($updated, 'NTFY_TOPIC', 'def', '# comment'), '# comment'));
    }

    public function test_alerts_test_needs_no_terminal_and_says_when_nothing_is_installed(): void
    {
        $this->app['config']->set('server-kit.servers', ['web' => ['host' => 'localhost', 'user' => 'admin']]);
        $this->app->bind(\PaulBonnette\ServerKit\Ssh\Ssh::class, fn () => new \PaulBonnette\ServerKit\Ssh\Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));

        // This computer has no alerts installed: the test says so (sudo may refuse first).
        $this->artisan('server:alerts', ['--test' => true, '--no-interaction' => true])
            ->expectsOutputToContain('web')
            ->assertFailed();
    }

    public function test_alerts_command_needs_a_terminal_or_yes(): void
    {
        $this->app['config']->set('server-kit.servers', ['web' => ['host' => 'localhost', 'user' => 'admin']]);

        $this->artisan('server:alerts', ['--no-interaction' => true])
            ->expectsOutputToContain('--yes')
            ->assertFailed();
    }

    public function test_output_shows_only_the_start_of_the_topic(): void
    {
        $masked = LoginAlerts::masked('server-kit-0a1b2c3d4e5f6a7b8c9d0e1f');

        $this->assertSame('server-kit-0a1b… (SERVER_KIT_NTFY_TOPIC in .env)', $masked);
        $this->assertStringNotContainsString('2c3d', $masked);
        $this->assertSame('abc… (SERVER_KIT_NTFY_TOPIC in .env)', LoginAlerts::masked('abcdefg'), 'a short topic: half of it at most');
    }
}
