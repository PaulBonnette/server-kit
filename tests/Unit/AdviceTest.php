<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Contracts\Console\Kernel;
use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Health is where you learn how to fix something: every problem comes with the exact command. */
class AdviceTest extends TestCase
{
    public function test_every_check_says_what_to_do_about_a_problem(): void
    {
        $server = $this->server();
        $files = glob(dirname(__DIR__, 2).'/src/Health/Checks/*.php');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $class = 'PaulBonnette\\ServerKit\\Health\\Checks\\'.basename($file, '.php');
            $check = $class === Checks\Missing::class ? new Checks\Missing('App\\Gone') : $this->app->make($class);
            $this->assertNotSame('', trim((string) $check->advice($server)), "{$class}: add advice(), so no warning is left without a way out");
        }
    }

    /** `fix` is gone, and advice only names commands there are. */
    public function test_every_command_named_in_the_code_and_docs_exists(): void
    {
        $known = array_map(fn ($name) => substr($name, 7), array_filter(array_keys($this->app->make(Kernel::class)->all()), fn ($name) => str_starts_with($name, 'server:')));
        $root = dirname(__DIR__, 2);
        $files = [new \SplFileInfo("{$root}/README.md"), new \SplFileInfo("{$root}/docs/REFERENCE.md"),
            ...iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/src", \FilesystemIterator::SKIP_DOTS)), false)];
        $wrong = [];
        foreach ($files as $file) {
            preg_match_all('/composer server ([a-z][a-z-]+)(?=[ `\'")\n]).*/', (string) file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $i => $name) {
                in_array($name, [...$known, 'from'], true) || $wrong[] = $file->getFilename().': '.$m[0][$i];
            }
        }
        $this->assertSame([], $wrong);
    }

    public function test_a_unit_that_is_down_comes_with_its_restart(): void
    {
        $server = $this->server();
        $services = (new Checks\Services)->evaluate($server, new Output("caddy=failed\nssh=active\ncron=active\nphp*-fpm=inactive"));
        $this->assertStringContainsString('composer server run --server=web -- sudo systemctl restart caddy', (string) $services->hint);
        $this->assertStringContainsString("-- sudo systemctl restart 'php*-fpm.service'", (string) $services->hint);
        $this->assertStringContainsString('-- sudo journalctl -u caddy -n 30', (string) $services->hint);

        $caddy = (new Checks\Caddy)->evaluate($server, new Output("installed=yes\nstate=failed"));
        $this->assertSame("Restart it: composer server run --server=web -- sudo systemctl restart caddy\nWhy: composer server run --server=web -- sudo journalctl -u caddy -n 30", $caddy->hint);
    }

    public function test_env_problems_share_one_command_that_names_the_values(): void
    {
        $server = $this->server(['url' => 'https://example.com']);
        $result = (new Checks\AppEnvironment)->evaluate($server, new Output("APP_ENV=production\nAPP_DEBUG=true\nAPP_URL=https://example.com\nSESSION_SECURE_COOKIE=false\nLOG_LEVEL=warning\nKEY_LENGTH=51\nMODE=640"));
        $this->assertSame('Run: composer server env --server=web  (in the editor set APP_DEBUG=false, SESSION_SECURE_COOKIE=true; the config cache is rebuilt after a change)', $result->hint);
        $this->assertStringEndsNotWith('; ', $result->message);
    }

    /** A file name on the server can't smuggle a command into the one you copy. */
    public function test_an_odd_file_name_stays_a_file_name(): void
    {
        $server = $this->server(['path' => '/srv/app']);
        $hint = (string) (new Checks\EnvCopies)->evaluate($server, new Output("folder=/srv/app\nfile=600 .env.swp\nfile=644 .env.a;echo HACKED"))->hint;
        $this->assertStringContainsString('-- sudo rm -f /srv/app/.env.swp  (', $hint);
        preg_match('/-- (\'sudo chmod.*)$/m', $hint, $m);
        $this->assertNotEmpty($m, $hint);
        // Through this computer's shell, then the server's, with a sudo that only prints what it got.
        $run = new Process(['bash', '-c', "sudo() { printf '<%s>' \"\$@\"; }; export -f sudo; bash -c {$m[1]}"]);
        $run->mustRun();
        $this->assertSame('<chmod><o=></srv/app/.env.a;echo HACKED>', $run->getOutput());
    }

    public function test_setup_only_takes_a_part_of_setup(): void
    {
        config(['server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin']]]);
        $this->artisan('server:setup', ['server-name' => 'web', '--only' => 'everything', '--yes' => true])
            ->expectsOutputToContain("--only=everything isn't a part of setup")
            ->assertFailed();
    }
}
