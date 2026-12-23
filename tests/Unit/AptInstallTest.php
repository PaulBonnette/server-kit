<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Health\Checks\AptPackages;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** SERVER_KIT_n_APT_INSTALL: one name for "extra apt packages", on a Laravel server, a Python one or a Pi. */
class AptInstallTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-apt-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_a_laravel_server_installs_its_packages_after_php(): void
    {
        $server = $this->server(['apt_install' => 'ffmpeg, imagemagick']);
        $this->assertSame(['ffmpeg', 'imagemagick'], $server->setting('apt_install'));
        $script = Provision::laravel($server);
        $this->assertStringContainsString("apt_get install --no-install-recommends 'ffmpeg' 'imagemagick'", $script);
        $this->assertStringContainsString('step=apt packages installed: ffmpeg, imagemagick', $script);
        $p = new Process(['bash', '-n'], input: $script);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringNotContainsString('apt packages installed', Provision::laravel($this->server()));
    }

    public function test_a_pi_and_a_python_server_still_take_them_and_the_gpio_group(): void
    {
        $pi = $this->server(['type' => 'pi-python', 'apt_install' => 'GPIO, python3-picamera2']);
        $this->assertContains('python3-picamera2', Provision::piPackages($pi));
        $this->assertContains('python3-smbus', Provision::piPackages($pi));
        $this->assertTrue($pi->setting('python.system_site_packages'));
    }

    public function test_group_names_and_odd_names_are_refused_where_they_make_no_sense(): void
    {
        foreach ([
            [['apt_install' => 'GPIO'], 'for a Raspberry Pi Python project'],
            [['apt_install' => 'bad name!'], "isn't an apt package name"],
            [['type' => 'sftp-backup', 'apt_install' => 'ffmpeg'], 'installs no extra packages on this type'],
        ] as [$entry, $says]) {
            try {
                $this->server($entry);
                $this->fail('refused');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        }
    }

    public function test_health_checks_they_are_installed_and_names_the_missing(): void
    {
        $check = new AptPackages;
        $server = $this->server(['apt_install' => 'ffmpeg,imagemagick']);
        $this->assertTrue($check->applies($server));
        $this->assertFalse($check->applies($this->server()));
        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("p0=ok\np1=ok\n"))->status);
        $bad = $check->evaluate($server, new Output("p0=ok\np1=missing\n"));
        $this->assertSame(Status::Fail, $bad->status);
        $this->assertStringContainsString('not installed: imagemagick', $bad->message);
        $this->assertStringContainsString('composer server setup', (string) $bad->hint);
        $p = new Process(['bash', '-n'], input: (string) $check->command($server));
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
    }

    public function test_edit_sets_apt_install_and_basic_auth_in_env_and_checks_them(): void
    {
        $this->app->setBasePath($this->dir);
        file_put_contents("{$this->dir}/.env", "SERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=deploy\nSERVER_KIT_1_TYPE=laravel-caddy\n");
        config(['server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'deploy']]]);

        $this->artisan('server:edit', ['--server' => 'web', '--apt-install' => 'FFmpeg, imagemagick'])->assertSuccessful();
        $this->artisan('server:edit', ['--server' => 'web', '--basic-auth' => 'friend:correct-horse-battery'])->expectsOutputToContain('Setup puts it on the server')->assertSuccessful();
        $env = (string) file_get_contents("{$this->dir}/.env");
        $this->assertStringContainsString("SERVER_KIT_1_APT_INSTALL=ffmpeg,imagemagick\n", $env);
        $this->assertStringContainsString('SERVER_KIT_1_BASIC_AUTH=friend:correct-horse-battery', $env);

        $this->artisan('server:edit', ['--server' => 'web', '--basic-auth' => 'short'])->assertFailed();
        $this->artisan('server:edit', ['--server' => 'web', '--apt-install' => 'bad name!x'])->assertFailed();
        $this->assertStringContainsString('SERVER_KIT_1_BASIC_AUTH=friend:', (string) file_get_contents("{$this->dir}/.env"), 'a refused value changes nothing');

        $this->artisan('server:edit', ['--server' => 'web', '--basic-auth' => '-', '--apt-install' => '-'])->assertSuccessful();
        $env = (string) file_get_contents("{$this->dir}/.env");
        $this->assertStringContainsString("SERVER_KIT_1_APT_INSTALL=\n", $env);
        $this->assertStringContainsString("SERVER_KIT_1_BASIC_AUTH=\n", $env);
        $this->assertMatchesRegularExpression('/^SERVER_KIT_1_USER=deploy$/m', $env);
    }

    public function test_software_recipes_work_on_a_pi_and_the_ones_built_for_other_machines_say_so(): void
    {
        $pi = $this->server(['type' => 'pi-python', 'software' => 'ffmpeg,rclone']);
        $this->assertSame(['ffmpeg', 'rclone'], $pi->setting('software_use'));
        $script = \PaulBonnette\ServerKit\Setup\Software::install($pi);
        $this->assertStringContainsString('# --- ffmpeg', $script);
        $this->assertStringContainsString('error=rclone is built for amd64 only, and this server is $arch', $script);
        $p = new Process(['bash', '-n'], input: $script);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertNull(\PaulBonnette\ServerKit\Setup\Software::problem($pi));
    }
}
