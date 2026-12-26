<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Composer\ServerCommand;
use PHPUnit\Framework\TestCase;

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
        $this->assertSame(['php', 'artisan', 'list', 'server'], ServerCommand::artisanCommand(['composer', 'server'], 'php'));
        $this->assertSame(['php', 'artisan', 'server:run', 'web', '--', 'journalctl', '-u', 'caddy', '-n', '30'],
            ServerCommand::artisanCommand(['composer', 'server', '-n', 'run', 'web', '--', 'journalctl', '-u', 'caddy', '-n', '30'], 'php'), 'what follows -- is for the server');
        $this->assertSame(['php', 'artisan', 'list', 'server'], ServerCommand::artisanCommand(['composer', 'server', '--help'], 'php'));
    }
}
