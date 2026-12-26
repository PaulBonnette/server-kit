<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Console\EnvCommand;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Health\Checks\AppEnvironment;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;

/** composer server env (edit .env as the app user) and composer server cache (config:cache after a change). */
class EnvCacheTest extends TestCase
{
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir().'/sk-envcache-'.getmypid();
        @mkdir(self::$dir.'/ok', 0777, true);
        @mkdir(self::$dir.'/broken', 0777, true);
        file_put_contents(self::$dir.'/ok/artisan', "<?php echo 'Configuration cached successfully.', PHP_EOL;\n");
        file_put_contents(self::$dir.'/broken/artisan', "<?php fwrite(STDERR, \"Syntax error in config/app.php\\n\"); exit(1);\n");
    }

    public static function tearDownAfterClass(): void
    {
        exec('rm -rf '.escapeshellarg(self::$dir));
    }

    protected function defineEnvironment($app): void
    {
        $me = (string) (posix_getpwuid(posix_geteuid())['name'] ?? get_current_user());
        $dir = sys_get_temp_dir().'/sk-envcache-'.getmypid();
        $app['config']->set('server-kit.app.user', $me);   // the app user is whoever runs the tests: no sudo needed
        $app['config']->set('server-kit.servers', [
            'ok' => ['host' => 'localhost', 'user' => 'deploy', 'path' => "{$dir}/ok"],
            'broken' => ['host' => 'localhost', 'user' => 'deploy', 'path' => "{$dir}/broken"],
            'pi' => ['host' => 'localhost', 'user' => 'pi', 'type' => 'pi-python', 'path' => '/srv/apps/pi'],
        ]);
        $app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));
    }

    public function test_the_scripts_are_valid_bash(): void
    {
        foreach ([DeployScripts::configCache('/var/www/app'), DeployScripts::envChecksum('/var/www/app'), EnvCommand::editCommand($this->app->make(ServerRepository::class)->find('ok'))] as $script) {
            $file = tempnam(sys_get_temp_dir(), 'sk');
            file_put_contents($file, $script);
            exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
            unlink($file);
            $this->assertSame(0, $code, implode("\n", $out)."\n".$script);
        }
    }

    public function test_the_editor_runs_as_the_app_user_in_the_app_folder(): void
    {
        $server = $this->app->make(ServerRepository::class)->find('ok');
        $command = EnvCommand::editCommand($server);

        $this->assertStringStartsWith("cd '".self::$dir."/ok'", $command);
        $this->assertStringContainsString('[ -d current ] && cd current', $command, 'a release folder: .env is in current/');
        $this->assertStringContainsString("sudo -n -u '".$server->setting('app.user')."'", $command, '.env belongs to the app user');
        $this->assertStringContainsString('"${EDITOR:-nano}" .env', $command);
    }

    public function test_cache_rebuilds_the_config_as_the_app_user(): void
    {
        $this->artisan('server:cache', ['--server' => 'ok'])
            ->expectsOutputToContain('config cache rebuilt')
            ->expectsOutputToContain('the app uses its .env as it is now')
            ->assertSuccessful();
    }

    public function test_cache_says_why_it_failed(): void
    {
        $this->artisan('server:cache', ['--server' => 'broken'])
            ->expectsOutputToContain('config:cache failed')
            ->expectsOutputToContain('Syntax error in config/app.php')
            ->assertFailed();
    }

    public function test_cache_is_for_laravel_servers(): void
    {
        $this->artisan('server:cache', ['--server' => 'pi'])->expectsOutputToContain('pi-python server')->assertFailed();
    }

    public function test_env_on_a_python_server_is_the_projects_and_its_programs_restart(): void
    {
        $pi = $this->app->make(ServerRepository::class)->find('pi');
        $this->assertStringContainsString("sudo -n -u 'pi' ", EnvCommand::editCommand($pi), "the project's user");

        $script = PythonDeploy::restart($pi);
        $this->assertStringContainsString('systemctl try-restart', $script);
        $file = tempnam(sys_get_temp_dir(), 'sk');
        file_put_contents($file, $script);
        exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
        unlink($file);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function test_env_stops_when_there_is_no_env_file_yet(): void
    {
        $this->artisan('server:env', ['--server' => 'ok'])
            ->expectsOutputToContain('has no .env yet')
            ->assertFailed();
    }

    public function test_the_health_hints_point_at_the_new_commands(): void
    {
        $check = new AppEnvironment;
        $server = $this->app->make(ServerRepository::class)->find('ok');
        $good = "APP_ENV=production\nAPP_DEBUG=false\nSTALE_CACHE=yes\n";
        $result = $check->evaluate($server, new Output($good));

        $this->assertStringContainsString('composer server cache --server=ok', (string) $result->hint);
    }

    public function test_ssh_starts_in_the_project_folder_on_ubuntu_and_on_a_pi(): void
    {
        $dir = self::$dir;
        $log = "{$dir}/ssh-calls";
        file_put_contents("{$dir}/echo-ssh", "#!/usr/bin/env bash\nprintf '%s\\n' \"\${@: -1}\" >> ".escapeshellarg($log)."\n");
        chmod("{$dir}/echo-ssh", 0755);
        @unlink($log);
        $this->app['config']->set('server-kit.servers', [
            'web' => ['host' => 'localhost', 'user' => 'deploy', 'path' => "{$dir}/ok"],
            'pi' => ['host' => 'localhost', 'user' => 'pi', 'type' => 'pi-python'],   // no PATH: deploy's default folder
            'pi2' => ['host' => 'localhost', 'user' => 'pi', 'type' => 'pi-python', 'path' => '/srv/apps/custom'],
        ]);
        $this->app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], "{$dir}/echo-ssh"));

        foreach (['web', 'pi', 'pi2'] as $name) {
            $this->artisan('server:ssh', ['name' => $name])->assertSuccessful();
        }
        $this->artisan('server:ssh', ['name' => 'web', '--here' => true])->assertSuccessful();
        $seen = file($log, FILE_IGNORE_NEW_LINES);

        $this->assertStringStartsWith("cd '{$dir}/ok'", $seen[0]);
        $this->assertStringStartsWith("cd '/srv/apps/pi'", $seen[1], 'a Pi without SERVER_KIT_n_PATH: the folder deploy gives it');
        $this->assertStringStartsWith("cd '/srv/apps/custom'", $seen[2]);
        $this->assertStringNotContainsString('cd ', $seen[3], '--here: the home folder');
    }
}
