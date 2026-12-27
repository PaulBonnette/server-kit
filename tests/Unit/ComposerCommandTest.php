<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Composer\ServerCommand;
use PaulBonnette\ServerKit\Console\DeployCommand;
use PaulBonnette\ServerKit\Console\VersionCommand;
use PaulBonnette\ServerKit\Deploy\GitRemote;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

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
            ServerCommand::artisanCommand(['composer', '--no-plugins', 'server', 'ssh', 'pi'], 'php'),
        );
    }

    /** -n goes along: a script that says "don't ask" never waits for an answer. */
    public function test_dont_ask_is_passed_on(): void
    {
        foreach ([['composer', '-n', 'server', 'health', 'web'], ['composer', '--no-interaction', 'server', 'health', 'web'],
            ['composer', 'server', '-n', 'health', 'web'], ['composer', 'server', 'health', 'web', '-n'], ['composer', 'server', 'health', '--no-interaction', 'web', '-n']] as $argv) {
            $this->assertSame(['php', 'artisan', 'server:health', '--no-interaction', 'web'], ServerCommand::artisanCommand($argv, 'php'), implode(' ', $argv));
        }
        $this->assertSame(['php', 'artisan', 'server:run', 'web', '--', 'tail', '-n', '5'],
            ServerCommand::artisanCommand(['composer', 'server', 'run', 'web', '--', 'tail', '-n', '5'], 'php'), 'after -- it is for the server');
    }

    /** Nor does it mean yes: nothing is put on a server without one. */
    public function test_dont_ask_is_not_a_yes(): void
    {
        $dir = sys_get_temp_dir().'/sk-noask-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/ssh", "#!/bin/sh\ncat >> {$dir}/sent\necho log=yes\necho goaccess=no\n");
        chmod("{$dir}/ssh", 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], "{$dir}/ssh"));
        config(['server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'url' => 'https://example.com']]]);

        $this->artisan('server:stats', ['--server' => 'web', '--no-interaction' => true])
            ->expectsOutputToContain("GoAccess (the report maker) isn't on web, and nobody to ask")->assertFailed();
        $this->assertStringNotContainsString('apt-get install', (string) file_get_contents("{$dir}/sent"));

        unlink("{$dir}/sent");
        file_put_contents("{$dir}/ssh", "#!/bin/sh\ncat >> {$dir}/sent\nexit 1\n");
        $command = $this->app->make(DeployCommand::class);
        $command->setLaravel($this->app);
        $input = new ArrayInput([], $command->getDefinition());
        $input->setInteractive(false);
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $out = new BufferedOutput));
        $url = (new \ReflectionMethod($command, 'access'))->invoke($command, $this->app->make(Ssh::class),
            $this->app->make(ServerRepository::class)->all()['web'], GitRemote::parse('git@github.com:you/shop.git'));
        $this->assertNull($url);
        $this->assertStringContainsString('composer server deploy web --yes', $out->fetch());
        $this->assertStringNotContainsString('ssh-keygen', (string) file_get_contents("{$dir}/sent"));
        array_map('unlink', (array) glob("{$dir}/*"));
        rmdir($dir);
    }

    public function test_help_is_the_help_of_the_command_you_name(): void
    {
        foreach (['server excuse --help', 'server excuse -h', 'server excuse -?', 'server -? excuse', 'server --help excuse', 'server help excuse', '--help server excuse', 'server excuse --server=web --check=dns -h', 'server -n excuse --help'] as $typed) {
            $this->assertSame(['php', 'artisan', 'server:excuse', '--help'], ServerCommand::artisanCommand(['composer', ...explode(' ', $typed)], 'php'), $typed);
        }
        foreach (['server --help', 'server -h', 'server -?', 'server help', 'help server'] as $typed) {
            $this->assertSame(['php', 'artisan', 'server:version', '--commands'], ServerCommand::artisanCommand(['composer', ...explode(' ', $typed)], 'php'), $typed);
        }
        $this->assertSame(['php', 'artisan', 'server:run', 'web', '--', 'df', '-h'],
            ServerCommand::artisanCommand(['composer', 'server', 'run', 'web', '--', 'df', '-h'], 'php'), 'after -- it is for the server');
    }

    public function test_no_sub_command_lists_commands(): void
    {
        $this->assertSame(['php', 'artisan', 'server:version', '--commands'], ServerCommand::artisanCommand(['composer', 'server'], 'php'));
        $this->assertSame(['php', 'artisan', 'server:run', '--no-interaction', 'web', '--', 'journalctl', '-u', 'caddy', '-n', '30'],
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
