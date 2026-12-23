<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\History;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class RollbackTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-rollback-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-r', $this->dir]))->run();
        parent::tearDown();
    }

    private function sh(string $script, ?string $cwd = null): Process
    {
        $p = new Process(['bash', '-c', "asroot() { \"\$@\"; }\n".$script], $cwd ?? $this->dir);
        $p->run();

        return $p;
    }

    private function commit(string $message, string $migration = ''): string
    {
        file_put_contents($this->dir.'/file.txt', $message);
        // A stand-in for artisan: `migrate` says which migration "ran" (the one named in the file), the rest succeed quietly.
        file_put_contents($this->dir.'/artisan', "<?php\nif (\$argv[1] === 'migrate') { foreach (file(__DIR__.'/migrations.txt', FILE_IGNORE_NEW_LINES) ?: [] as \$m) { echo \"  {\$m} ........ 5ms DONE\\n\"; } }\n");
        file_put_contents($this->dir.'/migrations.txt', $migration === '' ? '' : $migration."\n");
        $this->git('add -A');
        $this->git('commit -q -m '.escapeshellarg($message));

        return trim($this->git('rev-parse HEAD')->getOutput());
    }

    private function git(string $args): Process
    {
        return $this->sh('git -c user.name=t -c user.email=t@example.com '.$args);
    }

    private function history(): History
    {
        return History::parse($this->sh(DeployScripts::history($this->dir))->getOutput());
    }

    private function deploy(string $kind = 'deploy'): Process
    {
        $p = $this->sh(DeployScripts::install($this->dir, $kind));
        $this->assertSame(0, $p->getExitCode(), $p->getOutput().$p->getErrorOutput());

        return $p;
    }

    public function test_every_deploy_is_noted_and_the_one_before_is_the_target(): void
    {
        $this->git('init -q -b main');
        $a = $this->commit('first');
        $this->deploy();
        $b = $this->commit('second', '2026_01_02_000000_add_posts');
        $this->deploy();
        $c = $this->commit('third', '2026_01_03_000000_add_comments');
        $this->deploy();

        $h = $this->history();
        $this->assertSame('git', $h->layout);
        $this->assertSame($c, $h->head);
        $this->assertSame('main', $h->branch);
        $this->assertSame(0, $h->dirty);
        $this->assertSame([$a, $b, $c], array_column($h->deploys, 'commit'));
        $this->assertSame(['2026_01_02_000000_add_posts'], $h->deploys[1]['migrations']);
        $this->assertSame('third', $h->deploys[2]['subject']);

        $target = $h->target();
        $this->assertSame($b, $target['commit']);
        $this->assertSame(['2026_01_03_000000_add_comments'], $h->migrationsAfter($b));
        $this->assertSame(['2026_01_02_000000_add_posts', '2026_01_03_000000_add_comments'], $h->migrationsAfter($a));
        $this->assertSame($a, $h->target(substr($a, 0, 8))['commit']);
        $this->assertNull($h->target('deadbeef'));
        $this->assertNull($h->target('not a commit'));
    }

    public function test_the_rollback_script_puts_the_code_back_and_going_back_twice_goes_further_back(): void
    {
        $this->git('init -q -b main');
        $a = $this->commit('first');
        $this->deploy();
        $b = $this->commit('second');
        $this->deploy();
        $c = $this->commit('third');
        $this->deploy();

        $h = $this->history();
        $p = $this->sh(DeployScripts::rollback($this->dir, 'main', $h->target()['commit']));
        $this->assertSame(0, $p->getExitCode(), $p->getOutput().$p->getErrorOutput());
        $this->assertStringContainsString('code put back', $p->getOutput());
        $this->assertSame($b, trim($this->git('rev-parse HEAD')->getOutput()));
        $this->assertSame('second', file_get_contents($this->dir.'/file.txt'));
        $this->deploy('rollback');

        $h = $this->history();
        $this->assertSame($b, $h->head);
        $last = $h->deploys[count($h->deploys) - 1];
        $this->assertSame('rollback', $last['kind']);
        $this->assertSame($a, $h->target()['commit'], 'the next rollback goes before the second, not forward to the third');

        // A rollback is not a destination: --to takes only real deploys, and the rolled-back-from commit is one of them.
        $this->assertSame($c, $h->target(substr($c, 0, 7))['commit']);
    }

    public function test_changes_made_on_the_server_stop_the_rollback(): void
    {
        $this->git('init -q -b main');
        $a = $this->commit('first');
        $this->commit('second');
        file_put_contents($this->dir.'/file.txt', 'edited on the server');

        $p = $this->sh(DeployScripts::rollback($this->dir, 'main', $a));
        $this->assertSame(1, $p->getExitCode());
        $this->assertStringContainsString('error=files were changed on the server and would be lost: file.txt', $p->getOutput());
        $this->assertSame(1, $this->history()->dirty);
    }

    public function test_a_commit_that_is_gone_is_said_so(): void
    {
        $this->git('init -q -b main');
        $this->commit('first');
        $p = $this->sh(DeployScripts::rollback($this->dir, 'main', str_repeat('a', 40)));
        $this->assertSame(1, $p->getExitCode());
        $this->assertStringContainsString("is no longer on this server or in origin", $p->getOutput());
    }

    public function test_a_folder_that_is_not_a_clone_or_has_a_symlink_is_recognised(): void
    {
        $this->assertSame('none', $this->history()->layout);
        mkdir($this->dir.'/rel');
        symlink($this->dir.'/rel', $this->dir.'/current');
        $this->assertSame('symlink', $this->history()->layout);
    }

    public function test_the_scripts_are_valid_bash(): void
    {
        foreach ([DeployScripts::history('/var/www/app'), DeployScripts::rollback('/var/www/app', 'main', str_repeat('a', 40)), DeployScripts::install('/var/www/app', 'rollback')] as $script) {
            $p = new Process(['bash', '-n'], input: $script);
            $p->run();
            $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        }
    }

    public function test_parsing_ignores_lines_that_are_not_deploys(): void
    {
        $h = History::parse("layout=git\nhead=".str_repeat('b', 40)."\nbranch=main\ndirty=0\ndeploy=abc|zz|deploy|-|bad\ndeploy=1700000000|".str_repeat('b', 40)."|deploy|-|ok\nnoise\n");
        $this->assertCount(1, $h->deploys);
        $this->assertSame([], $h->deploys[0]['migrations']);
        $this->assertNull($h->target(), 'only one deploy: nothing earlier');
    }

    public function test_the_command_refuses_what_it_cannot_do(): void
    {
        config(['server-kit.servers' => ['pi' => ['host' => '192.0.2.5', 'user' => 'deploy', 'type' => 'pi-python', 'source' => '~/x']]]);
        $this->artisan('server:rollback', ['--server' => 'pi'])->expectsOutputToContain('rollback is for Laravel servers')->assertFailed();
    }

    /** The whole command, against a real clone on this computer standing in for the server (ssh runs the script here). */
    public function test_the_command_lists_and_rolls_back(): void
    {
        $this->git('init -q -b main');
        $a = $this->commit('first');
        $this->deploy();
        $b = $this->commit('second', '2026_01_02_000000_add_posts');
        $this->deploy();

        config([
            'server-kit.app.user' => trim((string) shell_exec('id -un')),
            'server-kit.servers' => ['web' => ['host' => 'localhost', 'user' => 'deploy', 'path' => $this->dir]],
        ]);
        $this->app->bind(\PaulBonnette\ServerKit\Ssh\Ssh::class, fn () => new \PaulBonnette\ServerKit\Ssh\Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));

        $this->artisan('server:rollback', ['--server' => 'web', '--list' => true])
            ->expectsOutputToContain(substr($b, 0, 7).' ← now')
            ->expectsOutputToContain('1 migration')
            ->assertSuccessful();

        // Migrations ran after the first deploy: deploy's own automatic rollback leaves it to you.
        $this->artisan('server:rollback', ['--server' => 'web', '--auto' => true, '--yes' => true])
            ->expectsOutputToContain('2026_01_02_000000_add_posts')
            ->expectsOutputToContain('Not rolled back by itself')
            ->assertFailed();
        $this->assertSame($b, trim($this->git('rev-parse HEAD')->getOutput()));

        $this->artisan('server:rollback', ['--server' => 'web', '--to' => 'deadbeef'])
            ->expectsOutputToContain('is not a deploy web remembers')
            ->assertFailed();

        // Said no: nothing changes.
        $this->artisan('server:rollback', ['--server' => 'web'])
            ->expectsConfirmation('Roll back?', 'no')
            ->assertFailed();
        $this->assertSame($b, trim($this->git('rev-parse HEAD')->getOutput()));
    }

    public function test_the_command_rolls_back_when_no_migration_stands_in_the_way(): void
    {
        $this->git('init -q -b main');
        $a = $this->commit('first');
        $this->deploy();
        $this->commit('second');
        $this->deploy();
        config([
            'server-kit.app.user' => trim((string) shell_exec('id -un')),
            'server-kit.servers' => ['web' => ['host' => 'localhost', 'user' => 'deploy', 'path' => $this->dir]],
        ]);
        $this->app->bind(\PaulBonnette\ServerKit\Ssh\Ssh::class, fn () => new \PaulBonnette\ServerKit\Ssh\Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));

        $this->artisan('server:rollback', ['--server' => 'web', '--yes' => true])
            ->expectsOutputToContain('Rolled web back to '.substr($a, 0, 7))
            ->assertSuccessful();
        $this->assertSame($a, trim($this->git('rev-parse HEAD')->getOutput()));
        $this->assertSame('first', file_get_contents($this->dir.'/file.txt'));
        $this->assertSame('rollback', $this->history()->deploys[2]['kind']);
    }
}
