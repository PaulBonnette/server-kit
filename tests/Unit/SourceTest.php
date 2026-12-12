<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Deploy\Source;
use PaulBonnette\ServerKit\Deploy\Upload;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;

class SourceTest extends TestCase
{
    public function test_a_source_is_a_git_address_or_a_folder(): void
    {
        $git = Source::parse('git@github.com:you/pi-sensor.git');
        $this->assertTrue($git->isGit());
        $this->assertSame('pi-sensor', $git->project());

        foreach (['~/pi-sensor', '/home/you/pi-sensor', './pi-sensor', '../pi-sensor'] as $value) {
            $this->assertTrue(Source::parse($value)->isFolder(), $value);
        }
        $this->assertSame('pi-sensor', Source::parse('/home/you/pi-sensor')->project());
        $this->assertSame('/home/you/pi-sensor', Source::parse('/home/you/pi-sensor/')->folder() === '/home/you/pi-sensor' ? '/home/you/pi-sensor' : 'wrong');

        $this->expectException(InvalidArgumentException::class);
        Source::parse('pi-sensor');
    }

    public function test_a_relative_folder_is_relative_to_the_project_and_home_is_expanded(): void
    {
        $this->assertSame('/work/ops/../pi-sensor', Source::parse('../pi-sensor')->folder('/work/ops'));
        $_SERVER['HOME'] = '/home/you';
        putenv('HOME=/home/you');
        $this->assertSame('/home/you/pi-sensor', Source::parse('~/pi-sensor')->folder());
    }

    public function test_the_server_reads_source_and_the_old_repo_name(): void
    {
        $new = $this->server(['type' => 'pi-python', 'source' => '~/pi-sensor']);
        $old = $this->server(['type' => 'pi-python', 'repo' => 'git@github.com:you/pi-sensor.git']);

        $this->assertTrue(Source::of($new)->isFolder());
        $this->assertTrue(Source::of($old)->isGit());
        $this->assertTrue(Source::of($this->server(['type' => 'pi-python']))->isOrigin());
        $this->assertSame('/srv/apps/pi-sensor', PythonDeploy::path($new));
        $this->assertSame('/srv/apps/pi-sensor', PythonDeploy::path($old));
    }

    public function test_a_source_that_is_neither_is_refused_with_its_setting_name(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_KIT_n_SOURCE');
        $this->server(['type' => 'pi-python', 'source' => 'nonsense']);
    }

    public function test_the_upload_runs_rsync_as_the_app_user_and_leaves_the_servers_own_files(): void
    {
        $server = $this->server(['type' => 'pi-python', 'source' => '~/pi-sensor', 'user' => 'admin', 'host' => '192.168.1.136']);
        $command = Upload::command(new Ssh(['BatchMode' => 'yes']), $server, '/home/you/pi-sensor', '/srv/apps/pi-sensor', 'pi');

        $this->assertSame('rsync', $command[0]);
        $this->assertContains('--delete', $command);
        $this->assertContains('--rsync-path=sudo -n -u \'pi\' -H rsync', $command);
        $this->assertContains('--filter=:- .gitignore', $command);
        $this->assertContains('--exclude=/.env', $command);
        $this->assertContains('--exclude=/.venv/', $command);
        $this->assertContains('--exclude=.git/', $command);
        $this->assertSame('/home/you/pi-sensor/', $command[count($command) - 2]);
        $this->assertSame('admin@192.168.1.136:/srv/apps/pi-sensor/', $command[count($command) - 1]);
        $e = $command[array_search('-e', $command, true) + 1];
        $this->assertStringContainsString('BatchMode=yes', $e);
        $this->assertStringNotContainsString('admin@', $e, 'the destination is left to rsync');
    }

    public function test_a_laravel_upload_keeps_what_the_server_and_composer_make(): void
    {
        $excludes = Upload::excludes($this->server());

        foreach (['/vendor/', '/storage/', '/.env', '/bootstrap/cache/', '/public/build/'] as $pattern) {
            $this->assertContains($pattern, $excludes);
        }
    }

    public function test_rsync_statistics_are_read(): void
    {
        $this->assertSame(12, Upload::transferred("Number of files: 40\nNumber of regular files transferred: 12\n"));
        $this->assertSame(1234, Upload::transferred('Number of files transferred: 1,234'));
        $this->assertSame(0, Upload::transferred('nothing'));
    }

    public function test_the_app_folder_follows_the_source(): void
    {
        $this->assertSame('/srv/apps/pi-sensor', $this->folder(['type' => 'pi-python', 'source' => 'git@github.com:you/pi-sensor.git']));
        $this->assertSame('/srv/apps/pi-sensor', $this->folder(['type' => 'pi-python', 'source' => '~/pi-sensor']));
        $this->assertSame('/srv/apps/sensors', $this->folder(['type' => 'pi-python'], 'sensors'));
        $this->assertSame('/var/www/my-site', $this->folder(['type' => 'laravel-caddy', 'source' => 'git@github.com:you/My_Site.git']));
        $this->assertSame('/var/www/'.basename(\PaulBonnette\ServerKit\Project::path()), $this->folder(['type' => 'laravel-caddy']) ?? '', 'no source: this project');
    }

    public function test_server_kit_n_path_in_env_is_refused_and_says_what_to_do(): void
    {
        $servers = \PaulBonnette\ServerKit\Servers\ServerList::fromEnv([
            'SERVER_KIT_1_ALIAS' => 'pi', 'SERVER_KIT_1_HOST' => '192.0.2.1', 'SERVER_KIT_1_TYPE' => 'pi-python', 'SERVER_KIT_1_PATH' => '/home/x/app',
        ]);
        $this->assertSame('/home/x/app', $servers['pi']['env_path']);

        config(['server-kit.servers' => $servers]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Remove the SERVER_KIT_n_PATH line');
        (new ServerRepository((array) config('server-kit')))->find('pi');
    }

    /** @param  array<string, mixed>  $entry */
    private function folder(array $entry, string $name = 'x'): ?string
    {
        config(['server-kit.servers' => [$name => ['host' => '192.0.2.1'] + $entry]]);

        return (new ServerRepository((array) config('server-kit')))->find($name)->path;
    }
}
