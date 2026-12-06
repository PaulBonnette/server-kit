<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;

/**
 * The selftest changes a server for good, so what it refuses matters most:
 * production, and anything not brand-new, before it changes a thing.
 * (The run itself needs a real new server: composer server selftest.)
 */
class SelftestTest extends TestCase
{
    private static string $newServerSsh;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('server-kit.servers', [
            'production' => ['host' => '203.0.113.1'],
            'web' => ['host' => '203.0.113.2', 'tags' => 'web,production'],
            'used' => ['host' => 'localhost', 'path' => sys_get_temp_dir()],
            'locked' => ['host' => 'unreachable.invalid'],
            'new' => ['host' => '203.0.113.3', 'path' => '/var/www/app'],
            'pi' => ['host' => '203.0.113.4', 'type' => 'python-pi'],
        ]);
        $app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));
    }

    /** An ssh that answers the way a brand-new server does: nothing found. */
    private function newServerSsh(): void
    {
        self::$newServerSsh = sys_get_temp_dir().'/server-kit-new-server-ssh';
        file_put_contents(self::$newServerSsh, "#!/bin/sh\ncat >/dev/null\necho probe=done\n");
        chmod(self::$newServerSsh, 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], self::$newServerSsh));
    }

    public function test_never_on_a_server_called_or_tagged_production(): void
    {
        $this->artisan('server:selftest', ['server-name' => 'production'])
            ->expectsOutputToContain('production is marked production: the selftest never runs on it.')
            ->assertFailed();
        $this->artisan('server:selftest', ['server-name' => 'web'])
            ->expectsOutputToContain('web is marked production')
            ->assertFailed();
    }

    public function test_production_servers_are_not_offered(): void
    {
        $this->artisan('server:selftest')
            ->expectsOutputToContain('Not offered, marked production: production, web')
            ->expectsChoice('Which server? It must be brand-new: the selftest changes it for good.', 'locked', ['used', 'locked', 'new', 'pi'])
            ->expectsOutputToContain("root can't log in with your SSH key")
            ->assertFailed();
    }

    public function test_a_server_that_isnt_new_is_refused_before_anything_changes(): void
    {
        $this->artisan('server:selftest', ['server-name' => 'used'])
            ->expectsOutputToContain("used isn't a brand-new server: nothing was changed.")
            ->expectsOutputToContain('the app folder')
            ->expectsOutputToContain('give it a new one')
            ->assertFailed();
        $this->assertDirectoryDoesNotExist(sys_get_temp_dir().'/server-kit-selftest-'.substr(sha1('localhost'), 0, 10), 'nothing left behind');

        $this->artisan('server:selftest', ['server-name' => 'locked'])
            ->expectsOutputToContain("root can't log in with your SSH key (server-kit's user command turns root login off, so it isn't new)")
            ->assertFailed();
    }

    public function test_a_new_server_still_needs_its_name_typed(): void
    {
        $this->newServerSsh();

        $this->artisan('server:selftest', ['server-name' => 'new'])
            ->expectsOutputToContain('new is brand-new')
            ->expectsOutputToContain('deploys this project to it')
            ->expectsQuestion('Type new to go on', 'yes')
            ->expectsOutputToContain('Not the name: nothing was changed.')
            ->assertFailed();

        $this->artisan('server:selftest', ['server-name' => 'new', '--no-interaction' => true])
            ->expectsOutputToContain("asks you to type the server's name")
            ->assertFailed();
    }

    public function test_it_deploys_the_project_so_the_project_needs_a_repository(): void
    {
        $this->newServerSsh();
        $empty = sys_get_temp_dir().'/server-kit-no-repo-'.getmypid();
        @mkdir($empty);
        $this->app->setBasePath($empty);

        $this->artisan('server:selftest', ['server-name' => 'new'])
            ->expectsOutputToContain('it has no origin')
            ->assertFailed();
        @rmdir($empty);
    }

    public function test_commands_write_the_env_laravel_points_at(): void
    {
        $this->app->useEnvironmentPath('/tmp/selftest-here');

        $this->assertSame('/tmp/selftest-here/.env', \PaulBonnette\ServerKit\Console\EnvFile::path($this->app));
    }

    public function test_a_passed_selftest_gives_your_known_hosts_the_new_key(): void
    {
        $dir = sys_get_temp_dir().'/server-kit-known-'.getmypid();
        @mkdir($dir);
        file_put_contents("{$dir}/mine", "203.0.113.3 ssh-ed25519 OLDKEY\n203.0.113.99 ssh-ed25519 OTHER\n");
        file_put_contents("{$dir}/known_hosts", "203.0.113.3 ssh-ed25519 NEWKEY\n");

        $command = $this->app->make(\PaulBonnette\ServerKit\Console\SelftestCommand::class);
        $command->setLaravel($this->app);
        $command->setOutput(new \Illuminate\Console\OutputStyle(new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\BufferedOutput));
        foreach (['dir' => $dir, 'alias' => 'new', 'host' => '203.0.113.3', 'knownHosts' => "{$dir}/mine"] as $property => $value) {
            (new \ReflectionProperty($command, $property))->setValue($command, $value);
        }
        (new \ReflectionMethod($command, 'carryHostKey'))->invoke($command);

        $mine = (string) file_get_contents("{$dir}/mine");
        $this->assertStringNotContainsString('OLDKEY', $mine);
        $this->assertStringContainsString('203.0.113.3 ssh-ed25519 NEWKEY', $mine);
        $this->assertStringContainsString('OTHER', $mine, 'other servers stay');
        (new \Symfony\Component\Process\Process(['rm', '-rf', $dir]))->run();
    }

    public function test_resume_only_after_a_selftest_stopped_there(): void
    {
        (new \Symfony\Component\Process\Process(['rm', '-rf', sys_get_temp_dir().'/server-kit-selftest-'.substr(sha1('203.0.113.3'), 0, 10)]))->run();

        $this->artisan('server:selftest', ['server-name' => 'new', '--resume' => true])
            ->expectsOutputToContain('Nothing to resume')
            ->assertFailed();
    }

    public function test_not_on_a_type_server_kit_doesnt_set_up_yet(): void
    {
        $this->artisan('server:selftest', ['server-name' => 'pi'])
            ->expectsOutputToContain("server-kit doesn't support python-pi yet")
            ->assertFailed();
    }
}
