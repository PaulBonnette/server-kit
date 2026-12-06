<?php

namespace PaulBonnette\ServerKit\Tests\Droplet;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/**
 * The release test: server-kit on a real, brand-new server, start to finish.
 *
 *   SERVER_KIT_DROPLET=203.0.113.9 composer test:droplet
 *
 * Give it a fresh cloud server (e.g. a DigitalOcean droplet, Ubuntu 26.04 or
 * later) that root can log in to with your SSH key. It runs what a developer
 * would: health on the fresh server, user, setup, health and health --list,
 * setup again (nothing may change), a reboot, and health once more, and
 * checks each result. It changes the server for good: use a throwaway one.
 *
 * It refuses a server that isn't fresh (an admin user already there), uses its
 * own known_hosts (droplets reuse addresses), and keeps its .env and config in
 * a temporary project folder: nothing of yours is read or changed. The address
 * comes from the environment only, so it never lands in the repository.
 */
class DropletTest extends TestCase
{
    /** After setup, before a deploy and without a domain, only these may be other than ok. */
    private const EXPECTED_AFTER_SETUP = [
        'firewall' => 'warn',    // SSH from one address only (this computer's): a lockout risk
        'access' => 'warn',      // one key only: add a backup key
        'app-env' => 'fail',     // no app deployed yet
        'http' => 'warn',        // no domain
        'exposed' => 'skip',
        'sitemap' => 'skip',
        'not-found' => 'skip',
    ];

    private string $dir;

    private string $host;

    protected function setUp(): void
    {
        $this->host = trim((string) getenv('SERVER_KIT_DROPLET'));
        if ($this->host === '') {
            $this->markTestSkipped('Set SERVER_KIT_DROPLET to the address of a brand-new server to run the release test.');
        }

        // Kept when the test fails, so SERVER_KIT_DROPLET_RESUME=1 can carry on from after setup.
        $this->dir = self::stateDir($this->host);
        $this->resume = (bool) getenv('SERVER_KIT_DROPLET_RESUME');
        if ($this->resume && ! is_file("{$this->dir}/.env")) {
            $this->fail('Nothing to resume: no earlier run on this server left its state behind. Run without SERVER_KIT_DROPLET_RESUME.');
        }
        if (! $this->resume) {
            (new Process(['rm', '-rf', $this->dir]))->run();
            @mkdir("{$this->dir}/config", 0755, true);
            file_put_contents("{$this->dir}/known_hosts", '');
            file_put_contents("{$this->dir}/.env", "SERVER_KIT_SSH_FROM=\n\nSERVER_KIT_1_ALIAS=droplet\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST={$this->host}\nSERVER_KIT_1_USER=root\nSERVER_KIT_1_PATH=/var/www/app\n");
        }

        parent::setUp();
        $this->app->setBasePath($this->dir);
        $this->reloadEnv();
    }

    private bool $resume = false;

    private static function stateDir(string $host): string
    {
        return sys_get_temp_dir().'/server-kit-droplet-'.substr(sha1($host), 0, 10);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && $this->status()->isSuccess()) {
            (new Process(['rm', '-rf', $this->dir]))->run();
        }
        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        // A known_hosts of its own: never touch yours, and a reused address is no problem.
        $app['config']->set('server-kit.ssh.options.UserKnownHostsFile', self::stateDir(trim((string) getenv('SERVER_KIT_DROPLET'))).'/known_hosts');
    }

    /** What the commands wrote to .env (the login user, who may SSH in, the ntfy topic), as config. */
    private function reloadEnv(): void
    {
        $env = Dotenv::parse((string) file_get_contents("{$this->dir}/.env"));
        config([
            'server-kit.servers' => ServerList::fromEnv($env),
            'server-kit.firewall.sources.admin' => ServerList::addresses($env['SERVER_KIT_SSH_FROM'] ?? ''),
            'server-kit.notify.topic' => $env['SERVER_KIT_NTFY_TOPIC'] ?? null,
        ]);
    }

    private function step(string $what): void
    {
        fwrite(STDERR, "\n▶ {$what}\n");
    }

    /** @return array<string, array{status: string, message: string}> check name => result */
    private function health(): array
    {
        Artisan::call('server:health', ['servers' => ['droplet'], '--json' => true]);
        $report = json_decode(Artisan::output(), true)[0] ?? null;
        $this->assertNotNull($report, 'health printed no report');
        $this->assertTrue($report['reachable'], 'health could not reach the droplet: '.($report['error'] ?? ''));

        $results = [];
        foreach ($report['checks'] as $check) {
            $this->assertStringNotContainsString('check crashed', $check['message'], $check['check']);
            $results[$check['check']] = ['status' => $check['status'], 'message' => $check['message']];
        }

        return $results;
    }

    /** Every check ok, except the ones $expected names, which must have exactly that status. */
    private function assertHealthy(array $results, array $expected, string $when): void
    {
        $wrong = [];
        foreach ($results as $check => $result) {
            $want = $expected[$check] ?? 'ok';
            if ($result['status'] !== $want) {
                $wrong[] = "{$check}: {$result['status']} (expected {$want}): {$result['message']}";
            }
        }
        $this->assertSame([], $wrong, $when);
    }

    private function command(string $command, array $arguments, int $exit = 0): string
    {
        $code = Artisan::call($command, $arguments);
        $output = Artisan::output();
        fwrite(STDERR, preg_replace('/^/m', '  ', $output));
        $this->assertSame($exit, $code, "{$command} exited with {$code}");
        $this->reloadEnv();

        return $output;
    }

    private function ssh(string $user, string $command): Process
    {
        $process = new Process(['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10', '-o', 'StrictHostKeyChecking=accept-new',
            '-o', "UserKnownHostsFile={$this->dir}/known_hosts", "{$user}@{$this->host}", $command]);
        $process->setTimeout(60);
        $process->run();

        return $process;
    }

    public function test_a_fresh_server_from_start_to_finish(): void
    {
        if ($this->resume) {
            $this->step('Resuming after setup: only on the server this test set up (hostname droplet)');
            $this->assertSame("droplet\n", $this->ssh('admin', 'hostname')->getOutput(), 'Not the server an earlier run of this test set up.');
            $this->afterSetup();

            return;
        }

        $this->step('The server is fresh: root logs in, no admin user yet');
        $probe = $this->ssh('root', 'id -u admin 2>/dev/null || echo no-admin');
        $this->assertTrue($probe->isSuccessful(), "root can't log in to {$this->host} with your key. The release test needs a brand-new server "
            .'(one server-kit has set up refuses root): rebuild it, or make a new one. '.trim($probe->getErrorOutput()));
        $this->assertStringContainsString('no-admin', $probe->getOutput(), 'This server already has an admin user: the release test needs a brand-new one.');

        $this->step('health on the fresh server: it finds what a new server lacks');
        $fresh = $this->health();
        $this->assertSame('ok', $fresh['os']['status'], $fresh['os']['message']);
        foreach (['firewall', 'admin-user', 'ssh', 'fail2ban'] as $check) {
            $this->assertSame('fail', $fresh[$check]['status'], "{$check} on a fresh server: {$fresh[$check]['message']}");
        }

        $this->step('server user: an admin with sudo, then key-only SSH and no root login');
        $this->command('server:user', ['server-name' => 'droplet', '--yes' => true]);
        $this->assertSame('admin', config('server-kit.servers.droplet.user'), '.env connects as admin now');
        $this->assertFalse($this->ssh('root', 'true')->isSuccessful(), 'root can still log in');
        $this->assertSame("root\n", $this->ssh('admin', 'sudo -n whoami')->getOutput(), 'admin has passwordless sudo');

        $this->step('server setup: everything the type needs');
        $setup = $this->command('server:setup', ['server-name' => 'droplet', '--yes' => true]);
        $this->assertStringContainsString('Some only pass after the app is deployed', $setup, 'setup says app-env and http wait for a deploy');
        $this->assertStringContainsString('test message sent from droplet', $setup, 'new alerts send a test message');
        $this->assertNotEmpty(config('server-kit.firewall.sources.admin'), 'setup let this computer in (SERVER_KIT_SSH_FROM)');

        $this->afterSetup();
    }

    /** From a set-up server on: what a fresh run checks after setup, and what a resumed run starts with. */
    private function afterSetup(): void
    {
        $this->step('health after setup');
        $this->assertHealthy($this->health(), self::EXPECTED_AFTER_SETUP, 'after setup (it rebooted when the updates needed it)');

        $this->step('health --list: one line, with the counts');
        $list = $this->command('server:health', ['servers' => ['droplet'], '--list' => true], exit: 1);
        $this->assertMatchesRegularExpression('/^droplet\s+no domain\s+'.preg_quote($this->host, '/').'\s+\d+ ✓  \d+ !  1 ✗$/mu', $list);
        $this->assertStringContainsString('composer server health --server=droplet', $list);

        $this->step('server setup again: nothing to change, nothing breaks');
        $again = $this->command('server:setup', ['server-name' => 'droplet', '--yes' => true]);
        $this->assertStringContainsString('login alerts already in place, nothing changed', $again, 'no second test message');
        $this->assertStringNotContainsString('test message sent', $again);
        $this->assertStringNotContainsString('rebooting', $again, 'nothing new to reboot for');
        $this->assertHealthy($this->health(), self::EXPECTED_AFTER_SETUP, 'after setup again');

        $this->step('reboot: everything comes back by itself');
        $this->ssh('admin', 'sudo -n systemctl reboot');
        sleep(15);
        $deadline = time() + 240;
        while (! $this->ssh('admin', 'true')->isSuccessful()) {
            $this->assertLessThan($deadline, time(), 'the server did not come back within 4 minutes of the reboot');
            sleep(5);
        }
        sleep(20);   // let services finish starting
        $this->assertHealthy($this->health(), self::EXPECTED_AFTER_SETUP, 'after the reboot');

        $this->step('audit: the security standard');
        $audit = $this->command('server:audit', ['servers' => ['droplet']]);
        $this->assertStringContainsString('No failures.', $audit);
    }
}
