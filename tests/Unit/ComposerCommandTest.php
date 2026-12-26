<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Composer\ServerCommand;
use PaulBonnette\ServerKit\Console\VersionCommand;
use PaulBonnette\ServerKit\Tests\TestCase;

class ComposerCommandTest extends TestCase
{
    public function test_forwards_to_artisan(): void
    {
        $this->assertSame(
            ['php', 'artisan', 'server:health', 'production', '--tag=web', '--details'],
            ServerCommand::artisanCommand(['/usr/bin/composer', 'server', 'health', 'production', '--tag=web', '--details'], 'php'),
        );
        $this->assertSame(
            ['php', 'artisan', 'server:ssh', 'pi'],
            ServerCommand::artisanCommand(['composer', '--no-interaction', 'server', 'ssh', 'pi'], 'php'),
        );
    }

    public function test_no_sub_command_lists_commands(): void
    {
        $this->assertSame(['php', 'artisan', 'server:version', '--commands'], ServerCommand::artisanCommand(['composer', 'server'], 'php'));
        $this->assertSame(['php', 'artisan', 'server:run', 'web', '--', 'journalctl', '-u', 'caddy', '-n', '30'],
            ServerCommand::artisanCommand(['composer', 'server', '-n', 'run', 'web', '--', 'journalctl', '-u', 'caddy', '-n', '30'], 'php'), 'what follows -- is for the server');
        $this->assertSame(['php', 'artisan', 'server:version', '--commands'], ServerCommand::artisanCommand(['composer', 'server', '--help'], 'php'));
    }

    public function test_version_says_which_server_kit_and_not_which_laravel(): void
    {
        $commit = 'a24f0e3e129897f129da1b4e5db34739760c2bee';
        $this->assertSame('0.1.1 (2026-12-26)', VersionCommand::text('v0.1.1', $commit, '2026-12-26T21:50:56+00:00'));
        $this->assertSame('dev-main a24f0e3 (2026-12-26)', VersionCommand::text('dev-main', $commit, '2026-12-26T12:00:00+00:00'));
        $this->assertSame('dev-main', VersionCommand::text('dev-main', '', ''), 'a linked folder has no commit or date');

        $this->assertSame(0, Artisan::call('server:version'));
        $this->assertMatchesRegularExpression('/^server-kit \S+/', Artisan::output());
        $this->assertSame(0, Artisan::call('server:version', ['--commands' => true]));
        $said = Artisan::output();
        $this->assertStringStartsWith('server-kit ', $said);
        $this->assertStringContainsString('server:health', $said);
        $this->assertStringNotContainsString('Laravel Framework', $said);
    }
}
