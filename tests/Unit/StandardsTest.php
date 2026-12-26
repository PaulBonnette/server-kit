<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Console\CheckCommand;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\PreDeployChecks;
use PaulBonnette\ServerKit\Deploy\PrePushHook;
use PaulBonnette\ServerKit\Deploy\Standards;
use PaulBonnette\ServerKit\Health\Checks\PushHook;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class StandardsTest extends TestCase
{
    private function folder(array $files = []): string
    {
        $dir = sys_get_temp_dir().'/sk-standards-'.bin2hex(random_bytes(4));
        mkdir($dir);
        foreach ($files as $name => $content) {
            @mkdir(dirname("{$dir}/{$name}"), 0755, true);
            file_put_contents("{$dir}/{$name}", $content);
        }

        return $dir;
    }

    private function repository(): string
    {
        $dir = $this->folder();
        $this->assertSame(0, (new Process(['git', 'init', '--quiet'], $dir))->run());

        return $dir;
    }

    public function test_every_standard_is_required_unless_config_says_otherwise(): void
    {
        $all = Standards::from(fn (string $key, mixed $default) => config("server-kit.{$key}", $default));
        $this->assertSame([true, true, true], [$all->phpstan, $all->pint, $all->tests]);

        config(['server-kit.app.pint' => false]);
        $some = Standards::from(fn (string $key, mixed $default) => config("server-kit.{$key}", $default));
        $this->assertSame([true, false, true], [$some->phpstan, $some->pint, $some->tests]);
    }

    public function test_the_starter_phpstan_file_covers_the_folders_there_are(): void
    {
        $neon = Standards::starterConfig($this->folder(['app/a.php' => '', 'routes/web.php' => '']));
        $this->assertStringContainsString("- app\n        - routes\n    level: 5", $neon);
        $this->assertStringNotContainsString('- routes', Standards::starterConfig($this->folder(['app/a.php' => ''])));
    }

    public function test_a_phpstan_file_below_the_minimum_level_is_not_enough(): void
    {
        $this->assertNull(Standards::levelProblem($this->folder(['phpstan.neon' => "parameters:\n    level: 5\n"])));
        $this->assertNull(Standards::levelProblem($this->folder(['phpstan.neon' => "parameters:\n    level: max\n"])));
        $this->assertStringContainsString('level 0', Standards::levelProblem($this->folder(['phpstan.neon.dist' => "parameters:\n    level: 0\n"])));
    }

    public function test_no_checks_in_composer_json_does_not_switch_required_tests_off(): void
    {
        $dir = $this->folder([
            'artisan' => '<?php echo "broken test"; exit(1);',
            'phpunit.xml' => '',
            'composer.json' => '{"extra":{"server-kit":{"before_deploy":null}}}',
        ]);
        $failure = (new PreDeployChecks($dir))->run(['folder' => $dir], 'auto', null, fn () => null, standards: new Standards(phpstan: false, pint: false, tests: true));

        $this->assertSame('php artisan test', $failure['command']);
    }

    public function test_the_hook_is_installed_recognised_and_removed(): void
    {
        $hook = new PrePushHook($dir = $this->repository());
        $this->assertSame(PrePushHook::MISSING, $hook->state());

        $this->assertNull($hook->install());
        $this->assertSame(PrePushHook::INSTALLED, $hook->state());
        $this->assertTrue(is_executable("{$dir}/.git/hooks/pre-push"));

        $this->assertTrue($hook->remove());
        $this->assertSame(PrePushHook::MISSING, $hook->state());
        $this->assertSame(PrePushHook::NO_GIT, (new PrePushHook($this->folder()))->state());
    }

    public function test_a_hook_of_your_own_is_left_alone(): void
    {
        $hook = new PrePushHook($dir = $this->repository());
        file_put_contents("{$dir}/.git/hooks/pre-push", "#!/bin/sh\necho mine\n");
        chmod("{$dir}/.git/hooks/pre-push", 0755);

        $this->assertSame(PrePushHook::OTHER, $hook->state());
        $this->assertStringContainsString('server:check --push', (string) $hook->install());
        $this->assertFalse($hook->remove());
        $this->assertStringEqualsFile("{$dir}/.git/hooks/pre-push", "#!/bin/sh\necho mine\n");
    }

    public function test_the_push_hook_check_is_only_for_servers_that_deploy_this_project(): void
    {
        $dir = $this->repository();
        $this->assertSame(0, (new Process(['git', 'remote', 'add', 'origin', 'git@github.com:you/ops.git'], $dir))->run());
        config(['server-kit.project' => $dir]);
        $check = new PushHook;
        $this->assertFalse($check->applies($this->server()), 'server-kit is not installed there: a hook could not run');
        mkdir("{$dir}/vendor/paulbonnette/server-kit", 0755, true);
        $applies = fn (array $entry) => (new PushHook)->applies($this->server($entry));

        $this->assertTrue($applies([]));
        $this->assertTrue($applies(['source' => 'https://github.com/you/ops']));
        $this->assertFalse($applies(['source' => 'https://github.com/you/testapp']));
        $this->assertFalse($applies(['source' => '~/somewhere']));
    }

    public function test_a_changed_host_key_is_not_taken_for_a_missing_login_key(): void
    {
        $ssh = $this->folder().'/ssh';
        file_put_contents($ssh, "#!/bin/sh\ncat >/dev/null\necho 'WARNING: REMOTE HOST IDENTIFICATION HAS CHANGED!' >&2\necho 'admin@203.0.113.9: Permission denied (publickey,password).' >&2\nexit 255\n");
        chmod($ssh, 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], $ssh));
        config(['server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'source' => 'git@github.com:you/web.git']]]);

        Artisan::call('server:setup', ['--server' => 'web', '--yes' => true, '--no-interaction' => true]);
        $printed = Artisan::output();

        $this->assertStringContainsString('--forget-key --user=root', preg_replace('/\s+/', ' ', $printed));
        $this->assertStringNotContainsString('SSH key yet', $printed);
    }

    public function test_setup_logs_in_as_root_when_only_root_gets_in(): void
    {
        $dir = $this->folder(['.env' => "SERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=admin\nSERVER_KIT_1_SOURCE=git@github.com:you/web.git\n"]);
        $ssh = "{$dir}/ssh";
        // root gets in (and setup is stopped at its first real step); admin is refused.
        file_put_contents($ssh, "#!/bin/sh\ncat >/dev/null\ncase \"$*\" in *root@*) echo error=stop-here;; *) echo 'admin@203.0.113.9: Permission denied (publickey).' >&2; exit 255;; esac\n");
        chmod($ssh, 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], $ssh));
        $this->app->useEnvironmentPath($dir);
        config(['server-kit.servers' => ServerList::fromEnv(Dotenv::parse(file_get_contents("{$dir}/.env")))]);

        Artisan::call('server:setup', ['--server' => 'web', '--yes' => true, '--no-interaction' => true]);
        $printed = Artisan::output();

        $this->assertStringContainsString("SERVER_KIT_1_USER=root\n", file_get_contents("{$dir}/.env"), $printed);
        $this->assertStringContainsString('stop-here', $printed);
        $this->assertStringNotContainsString('SSH key yet', $printed);
    }

    public function test_what_git_pushes_is_read_and_deletions_are_left_out(): void
    {
        $a = str_repeat('a', 40);
        $zero = str_repeat('0', 40);

        $this->assertSame([$a => ['main', 'wip']], CheckCommand::pushed("refs/heads/main {$a} refs/heads/main {$zero}\nHEAD {$a} refs/heads/wip {$zero}\n(delete) {$zero} refs/heads/old {$a}\n"));
        $this->assertSame([], CheckCommand::pushed(''));
    }

    public function test_the_first_clone_gets_the_commit_that_was_checked(): void
    {
        $this->assertStringContainsString("git reset -q --hard 'abc1234'", DeployScripts::cloneInto('git@example.com:a/b.git', '/var/www/b', 'main', 'abc1234'));
        $this->assertStringNotContainsString('reset', DeployScripts::cloneInto('git@example.com:a/b.git', '/var/www/b'));
    }

    public function test_a_refused_deploy_sends_nothing_to_the_server(): void
    {
        $folder = $this->folder(['composer.json' => '{}']);
        $log = "{$folder}-ssh.log";
        $ssh = "{$folder}-ssh";
        file_put_contents($ssh, "#!/bin/sh\necho \"\$@\" >> {$log}\nexit 1\n");
        chmod($ssh, 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], $ssh));
        config([
            'server-kit.app.before_deploy' => ['echo two tests broke; exit 1'],
            'server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'url' => 'https://example.com', 'source' => $folder]],
        ]);

        $code = Artisan::call('server:deploy', ['--server' => 'web', '--no-interaction' => true]);
        $printed = Artisan::output();

        $this->assertSame(1, $code, $printed);
        $this->assertStringContainsString('nothing was deployed', $printed);
        $this->assertFileDoesNotExist($log, 'the server was contacted');
    }
}
