<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Setup\ServerEnv;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class ServerEnvTest extends TestCase
{
    public function test_env_values_are_changed_or_added_and_nothing_else(): void
    {
        $dir = sys_get_temp_dir().'/server-kit-fix-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/.env", "# mine\nAPP_DEBUG=true\nAPP_DEBUG_OTHER=1\nKEEP=\"a b\"\n");

        // No sudo here: run the script's asroot as the current user.
        $script = str_replace('sudo -n "$@"', '"$@"', ServerEnv::set($this->server(['path' => $dir]), ['APP_DEBUG' => 'false', 'APP_NAME' => 'My "$HOME" shop']));
        $process = new Process(['bash', '-s']);
        $process->setInput($script);
        $process->mustRun();

        $this->assertSame("# mine\nAPP_DEBUG=false\nAPP_DEBUG_OTHER=1\nKEEP=\"a b\"\nAPP_NAME=\"My \\\"\\\$HOME\\\" shop\"\n", file_get_contents("{$dir}/.env"));
        unlink("{$dir}/.env");
        rmdir($dir);
    }
}
