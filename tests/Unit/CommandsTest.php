<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Console\SelftestCommand;
use PaulBonnette\ServerKit\Console\StatsCommand;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Ssh\SshError;
use PaulBonnette\ServerKit\Tests\TestCase;

class CommandsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('server-kit.servers', [
            'web' => ['host' => 'localhost', 'user' => 'deploy', 'path' => '/tmp/no-such-app', 'tags' => 'web'],
            'pi' => ['host' => 'localhost', 'user' => 'pi', 'type' => 'pi-python', 'path' => '/tmp/no-such-project'],
            'gone' => ['host' => 'unreachable.invalid', 'user' => 'deploy', 'tags' => 'old'],
        ]);
        $app['config']->set('server-kit.jobs', ['sensor-upload.service' => '15 minutes']);

        $app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));
    }

    public function test_list(): void
    {
        $this->artisan('server:list')
            ->expectsOutputToContain('server-kit is in beta')
            ->expectsOutputToContain('deploy@localhost')
            ->assertSuccessful();

        Artisan::call('server:list');
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/^Server +Domain +Address +(Tags +)?Ports +Type/m', $output, 'column headings');
        $this->assertMatchesRegularExpression('/^web +no domain +deploy@localhost/m', $output, 'one line per server');
    }

    public function test_health_runs_every_check_without_crashing(): void
    {
        Artisan::call('server:health', ['servers' => ['web', 'pi', 'gone'], '--json' => true]);
        $reports = json_decode(Artisan::output(), true);

        $this->assertSame(['web', 'pi', 'gone'], array_column($reports, 'server'));

        [$web, $pi, $gone] = $reports;
        $this->assertTrue($web['reachable']);
        $this->assertTrue($pi['reachable']);
        $this->assertFalse($gone['reachable']);
        $this->assertStringContainsString('Connection refused', $gone['error']);

        foreach ([$web, $pi] as $report) {
            $this->assertNotEmpty($report['checks']);
            foreach ($report['checks'] as $check) {
                $this->assertStringNotContainsString('check crashed', $check['message'], "{$report['server']}: {$check['check']}");
                $this->assertNotSame('no output from server', $check['message'], "{$report['server']}: {$check['check']}");
            }
        }

        // Role 'python' gets the Python check and no Laravel checks.
        $this->assertContains('python', array_column($pi['checks'], 'check'));
        $this->assertNotContains('app-env', array_column($pi['checks'], 'check'));
        $this->assertContains('app-env', array_column($web['checks'], 'check'));
        $this->assertContains('jobs', array_column($pi['checks'], 'check'));
    }

    public function test_health_exit_code_is_failure_when_something_fails(): void
    {
        $this->artisan('server:health', ['servers' => ['gone']])
            ->expectsOutputToContain('✗ connect         Connection refused (port 22)')
            ->assertFailed();
    }

    public function test_health_shows_every_check_and_warn_only_the_problems(): void
    {
        Artisan::call('server:health', ['servers' => ['web'], '--json' => true]);
        $checks = json_decode(Artisan::output(), true)[0]['checks'];
        $passed = array_values(array_filter($checks, fn ($c) => $c['status'] === 'ok'));
        $problems = array_values(array_filter($checks, fn ($c) => in_array($c['status'], ['warn', 'fail'], true)));
        $this->assertNotEmpty($passed, 'the fake server passes some checks');
        $this->assertNotEmpty($problems, 'and fails or warns on others');

        Artisan::call('server:health', ['servers' => ['web']]);
        $all = Artisan::output();
        foreach (array_merge($passed, $problems) as $check) {
            if ($check['check'] !== 'time') {   // the clock's reading comes and goes on a CI runner
                $this->assertMatchesRegularExpression('/^  .{9} \S '.preg_quote($check['check'], '/').'\s/mu', $all, $check['check']);
            }
        }
        $this->assertStringContainsString('--status=warn,fail shows only th', $all);
        $warnings = count(array_filter($checks, fn ($c) => $c['status'] === 'warn'));
        if ($warnings > 0) {
            $this->assertMatchesRegularExpression('/^[✗!] (\d+ checks? passed, )?(\d+ failures?, )?'.$warnings.' warnings? in \d+\.\ds on /mu', $all, 'the last line counts warnings too');
        }

        Artisan::call('server:health', ['servers' => ['web'], '--status' => ['warn,fail']]);
        $warn = Artisan::output();
        $this->assertStringContainsString('web', $warn);

        // 'web' is this machine, and a reading like the clock's can change between two runs (a CI
        // runner's does): compare only what read the same before and after.
        Artisan::call('server:health', ['servers' => ['web'], '--json' => true]);
        $after = array_column(json_decode(Artisan::output(), true)[0]['checks'], 'status', 'check');
        $stable = fn (array $check) => ($after[$check['check']] ?? null) === $check['status'];
        [$passed, $problems] = [array_filter($passed, $stable), array_filter($problems, $stable)];

        foreach ($problems as $check) {
            $this->assertMatchesRegularExpression('/^  .{9} \S '.preg_quote($check['check'], '/').'\s/mu', $warn, $check['check']);
        }
        foreach ($passed as $check) {
            $this->assertDoesNotMatchRegularExpression('/^  .{9} \S '.preg_quote($check['check'], '/').'\s/mu', $warn, $check['check']);
        }
    }

    public function test_health_list_shows_one_line_per_server_with_counts(): void
    {
        Artisan::call('server:health', ['servers' => ['web', 'pi', 'gone'], '--list' => true]);
        $output = Artisan::output();
        $lines = array_values(array_filter(explode("\n", $output), fn ($l) => preg_match('/^(web|pi|gone)\s/', $l)));

        $this->assertCount(3, $lines, 'one line per server');
        $this->assertMatchesRegularExpression('/^Server +Domain +Address +(Tags +)?(Open ports +)?Pass +Warn +Fail$/m', $output, 'column headings');
        $this->assertSame(['web', 'pi', 'gone'], array_map(fn ($l) => strtok($l, ' '), $lines), 'in the order they are configured');
        // The open ports column depends on the machine running the test ('firewall off' on a CI runner).
        // The selftest reads this same line.
        $this->assertMatchesRegularExpression(SelftestCommand::listLine('web', 'localhost'), $output);
        $this->assertMatchesRegularExpression('/^web\s+no domain\s+deploy@localhost\s+web\s+(\S.*?\s+)?\d+ +\d+ +\d+$/u', $lines[0]);
        $this->assertStringEndsWith('✗ Connection refused', $lines[2]);
        $this->assertStringContainsString('composer server health --server=', $output, 'says how to see the details');

        Artisan::call('server:health', ['servers' => ['web', 'pi', 'gone'], '--list' => true, '--status' => ['warn,fail']]);
        $this->assertStringContainsString('failing', Artisan::output());
    }

    public function test_every_command_with_status_refuses_a_value_that_is_not_valid(): void
    {
        $said = fn () => trim((string) preg_replace('/\s+/', ' ', Artisan::output()));
        $commands = array_keys(array_filter(Artisan::all(), fn ($command, $name) => str_starts_with($name, 'server:') && $command->getDefinition()->hasOption('status'), ARRAY_FILTER_USE_BOTH));
        sort($commands);
        $this->assertSame(['server:audit', 'server:health', 'server:list'], $commands);
        $valid = 'Valid values: ok, warn, fail, skip, excused';
        foreach ($commands as $command) {
            foreach (['--status', '--not-status'] as $option) {
                foreach (['', null] as $nothing) {   // --status= and --status
                    $this->assertSame(1, Artisan::call($command, [$option => [$nothing]]), $command);
                    $this->assertStringEndsWith("{$option} needs a value. {$valid}", $said());
                }
                foreach (['error' => 'error', 'warn,failed' => 'failed', 'WARN' => 'WARN', 'not-ok' => 'not-ok'] as $given => $wrong) {
                    $this->assertSame(1, Artisan::call($command, [$option => [$given]]), $command);
                    $output = $said();
                    $this->assertStringEndsWith("{$option}={$wrong} is not valid. {$valid}", $output);
                    $this->assertStringNotContainsString('localhost', $output, 'nothing was checked or listed');
                }
            }
            $this->assertSame(1, Artisan::call($command, ['--status' => ['warn'], '--not-status' => ['ok']]));
            $this->assertStringContainsString("--status and --not-status don't go together", $said());
            $this->assertSame(1, Artisan::call($command, ['--not-status' => ['ok,warn,fail', 'skip,excused']]));
            $this->assertStringContainsString('--not-status with every value leaves nothing to show', $said());
        }

        $this->assertSame(1, Artisan::call('server:list', ['--not-status' => ['ok']]));
        $this->assertStringContainsString('composer server health --list --not-status=ok', $said());
        $this->assertSame(1, Artisan::call('server:list', ['--status' => ['warn,fail']]));
        $this->assertStringContainsString('composer server health --list --status=warn,fail', $said());
        $this->assertSame(1, Artisan::call('server:health', ['--warn' => true]));
        $this->assertStringContainsString('--warn is now --status=warn,fail', $said());
    }

    public function test_status_filters_the_json_too(): void
    {
        Artisan::call('server:health', ['servers' => ['web'], '--json' => true, '--status' => ['ok']]);
        $report = json_decode(Artisan::output(), true)[0];
        $this->assertSame(['ok'], array_values(array_unique(array_column($report['checks'], 'status'))));
        $this->assertNotSame('ok', $report['status'], 'the status is still that of all its checks');

        Artisan::call('server:health', ['servers' => ['web'], '--json' => true, '--not-status' => ['ok']]);
        $statuses = array_column(json_decode(Artisan::output(), true)[0]['checks'], 'status');
        $this->assertNotEmpty($statuses);
        $this->assertNotContains('ok', $statuses);
    }

    public function test_local_checks_come_back_from_their_worker_processes(): void
    {
        Artisan::call('server:health', ['servers' => ['web', 'pi'], '--json' => true]);
        $reports = json_decode(Artisan::output(), true);
        $this->assertContains('http', array_column($reports[0]['checks'], 'check'));
        foreach ($reports as $report) {
            foreach ($report['checks'] as $check) {
                $this->assertStringNotContainsString('worker process', $check['message'], "{$report['server']}: {$check['check']}");
            }
        }
    }

    public function test_security_only_runs_security_and_patch_checks(): void
    {
        foreach (['server:health' => ['--security' => true], 'server:audit' => []] as $command => $options) {
            Artisan::call($command, ['servers' => ['web'], '--json' => true, ...$options]);
            $categories = array_unique(array_column(json_decode(Artisan::output(), true)[0]['checks'], 'category'));
            sort($categories);

            $this->assertSame(['patches', 'security'], $categories, $command);
        }
        Artisan::call('server:health', ['servers' => ['web'], '--json' => true]);
        $this->assertContains('system', array_column(json_decode(Artisan::output(), true)[0]['checks'], 'group'), 'asked again without it, in the same process: everything');
        $this->artisan('server:audit', ['servers' => ['web'], '--list' => true])
            ->expectsOutputToContain('audit is now: composer server health --security');
        $this->assertTrue($this->app->make(Kernel::class)->all()['server:audit']->isHidden());
    }

    public function test_a_group_is_checked_by_the_name_health_shows(): void
    {
        $groups = function (string $asked, array $more = []) {
            Artisan::call('server:health', ['servers' => ['web'], '--json' => true, '--group' => [$asked], ...$more]);

            return array_values(array_unique(array_column(json_decode(Artisan::output(), true)[0]['checks'], 'group')));
        };
        foreach (Check::GROUPS as $group) {
            $this->assertSame([$group], $groups($group));
        }
        $this->assertSame(['system', 'website'], $groups('website,system'));
        $this->assertSame(['access'], $groups('access', ['--security' => true]), 'both count');
    }

    public function test_run_by_tag(): void
    {
        $this->artisan('server:run', ['words' => ['web', 'echo', 'hello-from-server']])
            ->expectsOutputToContain('hello-from-server')
            ->assertSuccessful();
    }

    public function test_run_with_named_servers(): void
    {
        Artisan::call('server:run', ['--server' => ['web,pi'], 'words' => ['echo', 'named-ok']]);
        $out = Artisan::output();

        $this->assertStringContainsString('web', $out);
        $this->assertStringContainsString('pi', $out);
        $this->assertSame(2, substr_count($out, 'named-ok'));
    }

    public function test_run_without_a_command_is_an_error(): void
    {
        $this->artisan('server:run', ['--server' => ['web'], 'words' => []])->assertFailed();
    }

    public function test_named_and_positional_servers_are_the_same(): void
    {
        Artisan::call('server:health', ['--server' => ['web,pi'], '--json' => true]);
        $named = array_column(json_decode(Artisan::output(), true), 'server');

        Artisan::call('server:health', ['--server' => ['web', 'pi'], '--json' => true]);
        $repeated = array_column(json_decode(Artisan::output(), true), 'server');

        Artisan::call('server:health', ['servers' => ['web', 'pi'], '--json' => true]);
        $positional = array_column(json_decode(Artisan::output(), true), 'server');

        $this->assertSame(['web', 'pi'], $named);
        $this->assertSame($named, $repeated);
        $this->assertSame($named, $positional);
    }

    public function test_named_and_positional_together_is_an_error(): void
    {
        $this->artisan('server:health', ['servers' => ['web'], '--server' => ['pi']])
            ->expectsOutputToContain('not both')
            ->assertFailed();
    }

    public function test_user_command_needs_a_server_and_refuses_two(): void
    {
        $this->artisan('server:user', ['--yes' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Which server? Add --server=NAME.')
            ->assertFailed();

        $this->artisan('server:user', ['--server' => 'web,pi', '--yes' => true])
            ->expectsOutputToContain('one server at a time')
            ->assertFailed();
    }

    public function test_ssh_failures_are_explained(): void
    {
        $server = new Server('web', '203.0.113.9', 'root');
        $changed = "@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@\n@    WARNING: REMOTE HOST IDENTIFICATION HAS CHANGED!     @\n@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@\nHost key verification failed.\n";

        $this->assertSame("can't connect: the server's SSH host key changed. Rebuilt it? composer server edit web --forget-key. Not rebuilt? don't connect: another machine may be answering", SshError::explain($server, $changed));
        $this->assertStringContainsString("root doesn't accept this computer's SSH key. Key not installed? composer server setup --server=web", SshError::explain($server, "root@203.0.113.9: Permission denied (publickey).\n"));
        $this->assertSame("can't connect: Connection timed out (port 22). Switched off? check that it's on. New address? composer server edit web --host=NEW-ADDRESS. Locked out? https://github.com/PaulBonnette/server-kit#if-you-are-locked-out",
            SshError::explain($server, "Warning: Permanently added 'x' (ED25519) to the list of known hosts.\nssh: connect to host 203.0.113.9 port 22: Connection timed out\n"));

        // SSH only from SERVER_KIT_SSH_FROM: a timeout shows your local and public addresses, a reminder you may have moved.
        Http::fake(['api.ipify.org' => Http::response("192.0.2.77\n")]);
        $locked = new Server('web', '203.0.113.9', 'admin', config: ['firewall' => ['sources' => ['admin' => ['198.51.100.25']]]]);
        $this->assertMatchesRegularExpression("/ You moved\\? you're at (\\S+ local, )?192\\.0\\.2\\.77 public, and SSH is open only to SERVER_KIT_SSH_FROM\\. Locked out\\? https/",
            SshError::explain($locked, "ssh: connect to host 203.0.113.9 port 22: Connection timed out\n"));
        $this->assertSame("you're at 192.168.1.20 local, 192.0.2.77 public", SshError::whereYouAre('192.168.1.20', '192.0.2.77'));
        $this->assertSame("you're at 192.168.1.20 local", SshError::whereYouAre('192.168.1.20', null));
        $this->assertNull(SshError::whereYouAre(null, null));
        $this->assertStringNotContainsString("you're at", SshError::explain($locked, "ssh: connect to host 203.0.113.9 port 22: Connection refused\n"));
        $open = new Server('web', '203.0.113.9', 'admin', config: ['firewall' => ['ssh_from_anywhere' => true, 'sources' => ['admin' => ['198.51.100.25']]]]);
        $this->assertStringNotContainsString("you're at", SshError::explain($open, "ssh: connect to host 203.0.113.9 port 22: Connection timed out\n"));
    }

    public function test_the_only_server_is_used_without_naming_it(): void
    {
        config(['server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'path' => '/var/www/app']]]);

        $this->artisan('server:branch')
            ->doesntExpectOutputToContain('the only server in .env')
            ->assertSuccessful();
    }

    public function test_unknown_server_is_a_clear_error(): void
    {
        // One line, no stack trace, and the closest name when it's a near miss.
        $this->artisan('server:health', ['servers' => ['xyzzy']])
            ->expectsOutputToContain("No server or tag named 'xyzzy'. Servers: web, pi")
            ->assertFailed();
        $this->artisan('server:health', ['--server' => 'wbe'])
            ->expectsOutputToContain('Did you mean web?')
            ->assertFailed();
        $this->artisan('server:ssh', ['name' => 'p'])
            ->expectsOutputToContain('Did you mean pi?')
            ->assertFailed();
    }

    public function test_access_tests_the_usual_login_and_reports_missing_key_files(): void
    {
        $this->artisan('server:access', ['--server' => ['web']])
            ->expectsOutputToContain('✓ as')
            ->expectsOutputToContain('Only your usual login was tested');   // exit code depends on sudo in the test machine

        $this->artisan('server:access', ['--server' => ['web'], '--key' => ['/tmp/no-such-key']])
            ->expectsOutputToContain('key file not found')
            ->assertFailed();

        $this->artisan('server:access', ['--server' => ['gone']])
            ->expectsOutputToContain('Connection refused')
            ->assertFailed();
    }

    public function test_key_lists_keys(): void
    {
        $this->artisan('server:key', ['--server' => 'web'])
            ->expectsOutputToContain('web')
            ->assertSuccessful();
    }

    public function test_refused_key_helpers(): void
    {
        $this->assertSame(['publickey', 'password'], Access::methodsLeft("pi@h: Permission denied (publickey,password).\n"));
        $this->assertSame([], Access::methodsLeft("ssh: connect to host h port 22: Connection refused\n"));
        $this->assertTrue(Access::onWsl('Linux version 6.18.58.1-microsoft-standard-WSL2'));
        $this->assertFalse(Access::onWsl('Linux version 6.8.0-generic (buildd@ubuntu)'));
        $this->assertNull(Access::defaultPublicKeyFile('/tmp/no-such-key'));
    }

    public function test_check_and_tag_options_take_comma_lists(): void
    {
        Artisan::call('server:health', ['servers' => ['web'], '--check' => ['os,disk']]);
        $this->assertStringContainsString('Some checks of Server "web"', Artisan::output(), 'not a word on its health');
        Artisan::call('server:health', ['servers' => ['web'], '--check' => ['os,disk'], '--json' => true]);
        $checks = array_column(json_decode(Artisan::output(), true)[0]['checks'], 'check');

        $this->assertSame(['disk', 'os'], $checks);
    }

    public function test_user_refuses_to_give_the_app_user_sudo(): void
    {
        $this->artisan('server:user', ['--server' => 'web', '--name' => 'deploy', '--yes' => true])
            ->expectsOutputToContain('is the app user')
            ->assertFailed();
    }

    public function test_info_shows_each_server_and_its_code(): void
    {
        Artisan::call('server:info', ['servers' => ['web', 'gone']]);
        $out = Artisan::output();

        $this->assertStringContainsString('web  deploy@localhost · laravel-caddy', $out);
        $this->assertMatchesRegularExpression('/branch\s+main: (not deployed yet|.*not a git clone)/', $out);
        $this->assertStringContainsString('firewall', $out);
        $this->assertStringContainsString("can't connect", $out);   // gone
    }

    public function test_stats_reads_the_log_and_its_rolled_copies_with_addresses_anonymized(): void
    {
        $live = StatsCommand::report(null, false);
        $this->assertStringContainsString("sudo -n sh -c 'zcat -f /var/log/caddy/access.log*' | goaccess -", $live);
        $this->assertStringContainsString('--anonymize-ip', $live);
        $this->assertStringContainsString('"remote_ip":"%h"', $live, 'Caddy 2.6 writes remote_ip, not client_ip');
        $this->assertStringNotContainsString('--keep-last', $live);

        $html = StatsCommand::report(7, true);
        $this->assertStringContainsString('--keep-last=7', $html);
        $this->assertStringContainsString('-o "$out"', $html);
        $this->assertStringContainsString('rm -f "$out"', $html, 'no report is left on the server');

        $probe = StatsCommand::probe();
        $this->assertStringContainsString('echo "log=yes"', $probe);
        $this->assertStringContainsString('command -v goaccess', $probe);
    }

    public function test_an_address_nothing_answers_at_says_how_to_change_it(): void
    {
        $said = SshError::explain($this->server(), 'ssh: connect to host 192.0.2.1 port 22: No route to host');

        $this->assertStringContainsString('composer server edit ', $said);
        $this->assertStringContainsString('--host=NEW-ADDRESS', $said);
    }
}
