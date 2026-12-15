<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Health\Fixes;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Setup\ServerFixes;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class ServerFixesTest extends TestCase
{
    public function test_env_values_are_changed_or_added_and_nothing_else(): void
    {
        $dir = sys_get_temp_dir().'/server-kit-fix-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/.env", "# mine\nAPP_DEBUG=true\nAPP_DEBUG_OTHER=1\nKEEP=\"a b\"\n");

        // No sudo here: run the script's asroot as the current user.
        $script = str_replace('sudo -n "$@"', '"$@"', ServerFixes::setEnv($this->server(['path' => $dir]), ['APP_DEBUG' => 'false', 'APP_NAME' => 'My "$HOME" shop']));
        $process = new Process(['bash', '-s']);
        $process->setInput($script);
        $process->mustRun();

        $this->assertSame("# mine\nAPP_DEBUG=false\nAPP_DEBUG_OTHER=1\nKEEP=\"a b\"\nAPP_NAME=\"My \\\"\\\$HOME\\\" shop\"\n", file_get_contents("{$dir}/.env"));
        unlink("{$dir}/.env");
        rmdir($dir);
    }

    public function test_it_never_empties_the_login_users_own_keys(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ServerFixes::removeAppKeys($this->server(['user' => 'deploy']));
    }

    public function test_a_down_service_updates_and_reboot_have_fixes(): void
    {
        $server = $this->server();
        $services = (new Checks\Services)->evaluate($server, new Output("caddy=failed\nssh=active\ncron=active\nphp*-fpm=active"));
        $this->assertSame(['restart'], Fixes::of('services', $services));
        $this->assertSame(['caddy' => 'restart'], $services->restart);

        $reboot = (new Checks\RebootRequired)->evaluate($server, new Output("now=100\nuptime=10\nsince=50"));
        $this->assertSame(['reboot'], Fixes::of('reboot', $reboot));

        $now = time();
        $updates = (new Checks\PendingUpdates)->evaluate($server, new Output("total=5\nsecurity=2\nlists={$now}\nnow={$now}"));
        $this->assertSame(['updates'], Fixes::of('updates', $updates));
    }
}
