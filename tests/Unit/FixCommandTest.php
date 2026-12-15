<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;

class FixCommandTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('server-kit.servers', ['web' => ['host' => 'localhost', 'user' => 'deploy', 'path' => '/tmp/no-such-app']]);
        $app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));
    }

    public function test_without_a_terminal_it_says_what_it_would_run_and_changes_nothing(): void
    {
        $code = Artisan::call('server:fix', ['server-name' => 'web', '--check' => ['composer', 'php', 'app-env'], '--no-interaction' => true]);
        $said = Artisan::output();

        $this->assertStringContainsString('Nothing was changed', $said, $said);
        $this->assertStringNotContainsString('Checking again', $said);
        $this->assertSame(1, $code);
    }

    public function test_setup_only_takes_a_part_of_setup(): void
    {
        $this->artisan('server:setup', ['server-name' => 'web', '--only' => 'everything', '--yes' => true])
            ->expectsOutputToContain("--only=everything isn't a part of setup")
            ->assertFailed();
    }
}
