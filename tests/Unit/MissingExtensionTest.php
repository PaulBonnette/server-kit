<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Deploy\CheckTimings;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\PreDeployChecks;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** A PHP extension the app needs and a machine lacks is said plainly, with what to do, on the server and here. */
class MissingExtensionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if ((new Process(['composer', '--version']))->run() !== 0) {
            $this->markTestSkipped('composer is not installed here');
        }
        $this->dir = sys_get_temp_dir().'/sk-ext-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->dir);
        file_put_contents("{$this->dir}/composer.json", json_encode(['require' => ['ext-json' => '*', 'ext-nonexistentzip' => '*']]));
        file_put_contents("{$this->dir}/phpunit.xml", '<phpunit/>');
        $lock = new Process(['composer', 'update', '--no-install', '--ignore-platform-reqs', '--no-interaction', '-q'], $this->dir);
        $lock->run();
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_deploy_names_the_missing_extension_and_the_command_that_fixes_it(): void
    {
        $script = DeployScripts::install($this->dir, 'deploy', 'website');
        $p = new Process(['bash', '-n'], input: $script);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());

        $run = new Process(['bash'], input: "asroot() { \"\$@\"; }\n".$script);
        $run->run();
        $this->assertSame(1, $run->getExitCode());
        $this->assertStringContainsString('error=nonexistentzip extension not installed. Have you run: composer server setup website', $run->getOutput());
        $this->assertStringContainsString('standards.php.extensions in config/server-kit.php', $run->getOutput());
        $this->assertLessThan(200, strlen(trim($run->getOutput())), 'short enough to read at a glance');
        $this->assertStringNotContainsString('composer install (no dev', $run->getOutput(), 'stopped before installing');
    }

    public function test_several_missing_extensions_are_in_the_plural(): void
    {
        file_put_contents("{$this->dir}/composer.json", json_encode(['require' => ['ext-nonexistentzip' => '*', 'ext-nonexistentgd' => '*']]));
        (new Process(['composer', 'update', '--no-install', '--ignore-platform-reqs', '--no-interaction', '-q'], $this->dir))->run();
        $run = new Process(['bash'], input: "asroot() { \"\$@\"; }\n".DeployScripts::install($this->dir, 'deploy', 'website'));
        $run->run();
        $this->assertMatchesRegularExpression('/^error=nonexistent\w+ nonexistent\w+ extensions not installed\./m', $run->getOutput());
    }

    public function test_the_checks_here_say_which_extension_this_computer_lacks(): void
    {
        $failure = (new PreDeployChecks(sys_get_temp_dir(), new CheckTimings(sys_get_temp_dir().'/sk-t-'.bin2hex(random_bytes(3)))))
            ->run(['folder' => $this->dir], ['true'], null, fn () => null);

        $this->assertNotNull($failure);
        $this->assertStringStartsWith('composer install', $failure['command']);
        $this->assertStringContainsString("This computer's PHP lacks: nonexistentzip.", $failure['output']);
        $this->assertStringContainsString('sudo apt install php-nonexistentzip', $failure['output']);
    }
}
