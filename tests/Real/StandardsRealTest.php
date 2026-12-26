<?php

namespace PaulBonnette\ServerKit\Tests\Real;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The real thing: a new Laravel app with server-kit in it, real PHPStan, Pint and tests, and real
 * `git push` through the hook into a bare repository standing in for GitHub. Needs the network and
 * a few minutes, so it isn't in the default suite: vendor/bin/phpunit --testsuite Real
 */
class StandardsRealTest extends TestCase
{
    private static string $root;

    private static string $app;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir().'/sk-real-'.bin2hex(random_bytes(4));
        self::$app = self::$root.'/app';
        mkdir(self::$root);

        self::ok(['composer', 'create-project', 'laravel/laravel', self::$app, '--no-interaction', '--no-progress', '--prefer-dist'], self::$root);
        self::ok(['composer', 'config', 'repositories.server-kit', json_encode(['type' => 'path', 'url' => dirname(__DIR__, 2), 'options' => ['symlink' => true]])]);
        self::ok(['composer', 'config', 'allow-plugins.paulbonnette/server-kit', 'true']);
        self::ok(['composer', 'require', '--dev', 'paulbonnette/server-kit:@dev', '--no-interaction', '--no-progress']);

        self::ok(['git', 'init', '--quiet', '--bare', '--initial-branch=main', self::$root.'/github.git'], self::$root);
        self::ok(['git', 'init', '--quiet', '--initial-branch=main']);
        self::ok(['git', 'config', 'user.name', 'Test']);
        self::ok(['git', 'config', 'user.email', 'test@example.com']);
        self::ok(['git', 'remote', 'add', 'origin', self::$root.'/github.git']);
        self::commit('start');
        self::ok(['php', 'artisan', 'server:hooks', 'install']);
    }

    public static function tearDownAfterClass(): void
    {
        (new Process(['rm', '-rf', self::$root]))->run();
    }

    protected function tearDown(): void
    {
        self::ok(['git', 'checkout', '--quiet', '--force', 'main']);
        self::ok(['git', 'reset', '--quiet', '--hard', 'origin/main']);
        self::ok(['git', 'clean', '--quiet', '-fd']);
    }

    public function test_1_clean_code_arrives_and_the_missing_phpstan_setup_is_added(): void
    {
        // Laravel's own .gitignore lets editors' copies of .env in: stopped, with the command that fixes it.
        [$code, $printed] = self::push('main');
        $this->assertSame(1, $code, $printed);
        $this->assertStringContainsString('Nothing was pushed: the .gitignore you committed', $printed);
        self::ok(['php', 'artisan', 'server:hooks', 'gitignore']);
        self::commit('ignore copies of .env');

        [$code, $printed] = self::push('main');

        $this->assertSame(0, $code, $printed);
        $this->assertSame(self::head(), self::remote('main'), $printed);
        $this->assertStringContainsString('wrote one', $printed);
        $this->assertFileExists(self::$app.'/phpstan.neon');
        $this->assertStringContainsString('larastan/larastan', file_get_contents(self::$app.'/composer.json'));

        self::commit('phpstan');
        [$code, $printed] = self::push('main');
        $this->assertSame(0, $code, $printed);
    }

    public function test_2_a_type_error_never_arrives(): void
    {
        $this->assertRefused('app/Broken.php', "<?php\n\nnamespace App;\n\nclass Broken\n{\n    public function number(): int\n    {\n        return 'not a number';\n    }\n}\n", 'phpstan analyse');
    }

    public function test_3_unformatted_code_never_arrives(): void
    {
        $this->assertRefused('app/Messy.php', "<?php\nnamespace App;\nclass Messy {\n      public function one() : int { return 1 ; }\n}\n", 'pint --test');
    }

    public function test_4_a_failing_test_stops_main_but_not_work_in_progress(): void
    {
        $test = "<?php\n\nnamespace Tests\\Unit;\n\nuse PHPUnit\\Framework\\TestCase;\n\nclass BrokenTest extends TestCase\n{\n    public function test_broken(): void\n    {\n        \$this->assertSame(1, 2);\n    }\n}\n";
        $this->assertRefused('tests/Unit/BrokenTest.php', $test, 'php artisan test');

        self::ok(['git', 'reset', '--quiet', '--hard', 'origin/main']);
        self::ok(['git', 'checkout', '--quiet', '-b', 'wip']);
        file_put_contents(self::$app.'/tests/Unit/BrokenTest.php', $test);
        self::commit('unfinished');
        [$code, $printed] = self::push('wip');

        $this->assertSame(0, $code, $printed);
        $this->assertSame(self::head(), self::remote('wip'));
    }

    public function test_5_deploy_refuses_the_same_code_without_touching_a_server(): void
    {
        file_put_contents(self::$app.'/app/Broken.php', "<?php\n\nnamespace App;\n\nclass Broken\n{\n    public function number(): int\n    {\n        return 'not a number';\n    }\n}\n");
        file_put_contents(self::$root.'/ssh', "#!/bin/sh\necho \"\$@\" >> ".self::$root."/ssh.log\nexit 1\n");
        chmod(self::$root.'/ssh', 0755);
        file_put_contents(self::$app.'/config/server-kit.php', "<?php\n\nreturn [\n    'ssh' => ['binary' => '".self::$root."/ssh'],\n    'servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'url' => 'https://example.com', 'source' => '".self::$app."']],\n];\n");

        [$code, $printed] = self::run_(['php', 'artisan', 'server:deploy', '--server=web', '--no-interaction']);

        $this->assertSame(1, $code, $printed);
        $this->assertStringContainsString('nothing was deployed', $printed);
        $this->assertFileDoesNotExist(self::$root.'/ssh.log', 'the server was contacted');
    }

    private function assertRefused(string $file, string $content, string $expected): void
    {
        $before = self::remote('main');
        file_put_contents(self::$app."/{$file}", $content);
        self::commit('broken');

        [$code, $printed] = self::push('main');

        $this->assertNotSame(0, $code, $printed);
        $this->assertStringContainsString($expected, $printed);
        $this->assertStringContainsString('nothing was pushed', $printed);
        $this->assertSame($before, self::remote('main'), 'the broken commit arrived');
    }

    private static function commit(string $message): void
    {
        self::ok(['git', 'add', '-A']);
        self::ok(['git', 'commit', '--quiet', '-m', $message]);
    }

    /** @return array{int, string} */
    private static function push(string $branch): array
    {
        return self::run_(['git', 'push', 'origin', $branch]);
    }

    private static function head(): string
    {
        return trim(self::run_(['git', 'rev-parse', 'HEAD'])[1]);
    }

    private static function remote(string $branch): string
    {
        return trim(self::run_(['git', '--git-dir', self::$root.'/github.git', 'rev-parse', "refs/heads/{$branch}"])[1]);
    }

    /** @return array{int, string} */
    private static function run_(array $command, ?string $dir = null): array
    {
        // This test's own Laravel settings must not leak into the app's.
        $clean = array_fill_keys(array_filter(array_keys(getenv()), fn (string $name) => preg_match('/^(APP_|DB_|CACHE_|SESSION_|QUEUE_|LOG_|MAIL_|SERVER_KIT_)/', $name) === 1), false);
        $process = new Process($command, $dir ?? self::$app, $clean, null, 900);
        $process->run();

        return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
    }

    private static function ok(array $command, ?string $dir = null): void
    {
        [$code, $printed] = self::run_($command, $dir);
        if ($code !== 0) {
            throw new \RuntimeException(implode(' ', $command)." failed:\n{$printed}");
        }
    }
}
