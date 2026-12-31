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

    private function failing(array $standard): string
    {
        $script = DeployScripts::install($this->dir, 'deploy', 'website', $standard);
        $p = new Process(['bash', '-n'], input: $script);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());

        $run = new Process(['bash'], input: "asroot() { \"\$@\"; }\n".$script);
        $run->run();
        $this->assertSame(1, $run->getExitCode());
        $this->assertStringNotContainsString('composer installed (no dev', $run->getOutput(), 'stopped before installing');

        return trim($run->getOutput());
    }

    public function test_a_folder_that_came_without_laravels_own_folders_can_be_installed(): void
    {
        // What Laravel does after composer install: it stops when bootstrap/cache isn't there.
        file_put_contents("{$this->dir}/composer.json", json_encode(['scripts' => ['post-autoload-dump' => 'test -w bootstrap/cache && test -w storage/logs']]));
        unlink("{$this->dir}/composer.lock");
        $run = new Process(['bash'], input: DeployScripts::install($this->dir, 'deploy', 'website', []));
        $run->run();
        $this->assertStringContainsString('step=composer installed', $run->getOutput());
        $this->assertStringNotContainsString('composer install failed', $run->getOutput());
    }

    public function test_a_standard_extension_only_asks_whether_setup_was_run(): void
    {
        $out = $this->failing(['json', 'nonexistentzip']);
        $this->assertSame('error=nonexistentzip extension not installed. Have you run "composer server setup website"?', $out);
    }

    public function test_one_that_is_not_standard_says_where_to_add_it_on_a_new_line(): void
    {
        $out = $this->failing(['json']);
        $this->assertSame('error=nonexistentzip isn\'t a standard PHP extension for server-kit. Add it to standards.php.extensions in config/server-kit.php, then run "composer server setup website".', $out);
        $this->assertStringNotContainsString('Have you run', $out, 'no doubt about setup for one setup would not install');
    }

    public function test_both_kinds_are_told_apart_on_two_lines(): void
    {
        file_put_contents("{$this->dir}/composer.json", json_encode(['require' => ['ext-gdish' => '*', 'ext-oddball' => '*']]));
        (new Process(['composer', 'update', '--no-install', '--ignore-platform-reqs', '--no-interaction', '-q'], $this->dir))->run();
        $out = $this->failing(['gdish']);
        [$first, $second] = explode('\\n', $out);
        $this->assertSame('error=gdish extension not installed. Have you run "composer server setup website"?', $first);
        $this->assertStringStartsWith("oddball isn't a standard PHP extension", $second);
    }

    public function test_several_missing_extensions_are_in_the_plural(): void
    {
        file_put_contents("{$this->dir}/composer.json", json_encode(['require' => ['ext-nonexistentzip' => '*', 'ext-nonexistentgd' => '*']]));
        (new Process(['composer', 'update', '--no-install', '--ignore-platform-reqs', '--no-interaction', '-q'], $this->dir))->run();
        $run = new Process(['bash'], input: "asroot() { \"\$@\"; }\n".DeployScripts::install($this->dir, 'deploy', 'website', ['nonexistentzip', 'nonexistentgd']));
        $run->run();
        $this->assertMatchesRegularExpression('/^error=nonexistent\w+ nonexistent\w+ extensions not installed\./m', $run->getOutput());
    }

    /** Composer ends with every ini file PHP reads, a line each: the reason is far above them. */
    public function test_a_computer_with_many_extensions_still_gets_the_reason(): void
    {
        mkdir("{$this->dir}/ini");
        foreach (range(1, 60) as $i) {
            touch("{$this->dir}/ini/{$i}-more.ini");
        }
        // The checks run in a clean environment, so the extra files are given to the step itself.
        $checks = new PreDeployChecks(sys_get_temp_dir(), new CheckTimings(sys_get_temp_dir().'/sk-t-'.bin2hex(random_bytes(3))));
        $failure = (new \ReflectionMethod($checks, 'step'))->invoke($checks, 'composer install --no-interaction', $this->dir, ['PHP_INI_SCAN_DIR' => ":{$this->dir}/ini"] + PreDeployChecks::cleanEnvironment(), fn () => null, null);
        $this->assertStringContainsString("This computer's PHP lacks: nonexistentzip.", (string) $failure['output']);
        $this->assertStringNotContainsString('-more.ini', $failure['output']);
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
