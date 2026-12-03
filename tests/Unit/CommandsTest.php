<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;

class CommandsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('server-kit.servers', [
            'web' => ['host' => 'localhost', 'user' => 'deploy', 'path' => '/tmp/no-such-app', 'tags' => 'web'],
            'pi' => ['host' => 'localhost', 'user' => 'pi', 'role' => 'python', 'path' => '/tmp/no-such-project'],
            'gone' => ['host' => 'unreachable.invalid', 'tags' => 'old'],
        ]);
        $app['config']->set('server-kit.jobs', ['sensor-upload.service' => '15 minutes']);
        $app['config']->set('server-kit.backups', ['path' => '/tmp/no-backups-here', 'max_age' => '1 day']);

        $app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));
    }

    public function test_list(): void
    {
        $this->artisan('server:list')
            ->expectsOutputToContain('work in progress')
            ->expectsOutputToContain('deploy@localhost')
            ->assertSuccessful();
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
            ->expectsOutputToContain('unreachable')
            ->assertFailed();
    }

    public function test_audit_only_runs_security_and_patch_checks(): void
    {
        Artisan::call('server:audit', ['servers' => ['web'], '--json' => true]);
        $categories = array_unique(array_column(json_decode(Artisan::output(), true)[0]['checks'], 'category'));
        sort($categories);

        $this->assertSame(['patches', 'security'], $categories);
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
        $this->expectExceptionMessage('not both');
        Artisan::call('server:health', ['servers' => ['web'], '--server' => ['pi']]);
    }

    public function test_user_command_needs_a_server_and_refuses_two(): void
    {
        $this->artisan('server:user', ['--yes' => true])->assertFailed();

        $this->expectExceptionMessage('one server at a time');
        Artisan::call('server:user', ['--server' => 'web,pi', '--yes' => true]);
    }

    public function test_unknown_server_is_a_clear_error(): void
    {
        $this->expectExceptionMessage("No server or tag named 'nope'");
        Artisan::call('server:health', ['servers' => ['nope']]);
    }
}
