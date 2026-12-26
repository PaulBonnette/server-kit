<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\GitIgnore;
use PaulBonnette\ServerKit\Deploy\PushGuard;
use PaulBonnette\ServerKit\Health\Checks\EnvCopies;
use PaulBonnette\ServerKit\Health\Checks\GitSecrets;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class GitSecretsTest extends TestCase
{
    private const SECRET = 'not-a-real-token-12345';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-gitsecrets-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->git('init', '--quiet');
        $this->git('remote', 'add', 'origin', 'git@github.com:acme/shop.git');
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function git(string ...$args): string
    {
        $git = new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', '-c', 'core.excludesFile=/dev/null', ...$args], $this->dir);
        $git->mustRun();

        return $git->getOutput();
    }

    /** A copy of .env that was committed, then deleted. */
    private function leak(bool $pushed = true): void
    {
        file_put_contents("{$this->dir}/.env.swp", "b0VIM 9.1\0\0APP_NAME=Shop\0API_TOKEN=".self::SECRET."\0");
        $this->git('add', '-f', '.env.swp');
        $this->git('commit', '-qm', 'oops');
        $this->git('rm', '-q', '.env.swp');
        $this->git('commit', '-qm', 'gone');
        $pushed && $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        (new GitIgnore($this->dir))->add();
    }

    private function check(): Result
    {
        $server = $this->server(['source' => $this->dir]);
        $this->assertTrue((new GitSecrets)->applies($server));

        return (new GitSecrets)->evaluate($server, null);
    }

    public function test_gitignore_gets_a_line_for_every_copy_and_only_once(): void
    {
        file_put_contents("{$this->dir}/.gitignore", "/vendor\n.env");
        $git = new GitIgnore($this->dir);
        $this->assertContains('\#.env#', $git->missing());
        $this->assertNotContains('.env', $git->missing());

        $this->assertNotEmpty($git->add());
        $this->assertSame([], $git->missing());
        $this->assertSame([], $git->add());
        $this->assertStringStartsWith("/vendor\n.env\n", (string) file_get_contents("{$this->dir}/.gitignore"));

        foreach (DeployScripts::EDITOR_COPIES as $pattern) {
            foreach (GitIgnore::samples($pattern) as $name) {
                file_put_contents("{$this->dir}/{$name}", 'x');
            }
        }
        file_put_contents("{$this->dir}/.env.example", 'x');
        $this->assertSame("?? .env.example\n?? .gitignore\n", $this->git('status', '--porcelain', '-uall'));
    }

    public function test_a_public_github_project_that_leaks_a_secret_in_use_fails(): void
    {
        Http::fake(['github.com/acme/shop' => Http::response('', 200)]);
        $this->leak();
        file_put_contents("{$this->dir}/.env", 'API_TOKEN="'.self::SECRET."\"\n");

        $result = $this->check();

        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('on GitHub (acme/shop, PUBLIC: anyone can read it): .env.swp, with API_TOKEN still in use', $result->message);
        $this->assertStringContainsString('Make it private now', (string) $result->hint);
        $this->assertStringNotContainsString(self::SECRET, json_encode($result->toArray()));
        Http::assertSent(fn ($request) => ! $request->hasHeader('Authorization'));
    }

    public function test_a_private_one_warns_until_the_secret_is_changed(): void
    {
        Http::fake(['github.com/acme/shop' => Http::response('', 404)]);
        $this->leak();
        file_put_contents("{$this->dir}/.env", 'API_TOKEN='.self::SECRET."\n");
        $result = $this->check();
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('on GitHub (acme/shop, private)', $result->message);

        file_put_contents("{$this->dir}/.env", "API_TOKEN=a-new-token-67890\n");
        $result = $this->check();
        $this->assertSame(Status::Ok, $result->status, $result->message);
    }

    public function test_no_answer_from_github_is_said_and_an_unpushed_leak_isnt_githubs(): void
    {
        Http::fake(['github.com/*' => Http::response('', 503)]);
        $this->leak(pushed: false);
        file_put_contents("{$this->dir}/.env", 'API_TOKEN='.self::SECRET."\n");
        $this->assertStringContainsString('committed on this computer, not pushed: .env.swp, with API_TOKEN', $this->check()->message);
        Http::assertNothingSent();

        $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        $this->assertStringContainsString("couldn't tell whether it is private", $this->check()->message);
    }

    public function test_a_copy_in_a_commit_on_its_way_out_is_stopped_with_the_fix_that_works(): void
    {
        (new GitIgnore($this->dir))->add();
        $this->git('add', '.gitignore');
        $this->git('commit', '-qm', 'first');
        $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        $this->assertNull(PushGuard::problem($this->dir, 'HEAD', 'origin'));
        $first = trim($this->git('rev-parse', '--short', 'HEAD'));

        // In the last commit: amend it.
        file_put_contents("{$this->dir}/.env.swp", self::SECRET);
        $this->git('add', '-f', '.env.swp');
        $this->git('commit', '-qm', 'oops');
        [$message, $fix] = PushGuard::problem($this->dir, 'HEAD', 'origin');
        $this->assertStringContainsString('.env.swp (in commit '.trim($this->git('rev-parse', '--short', 'HEAD')).')', $message);
        $this->assertStringContainsString('git commit --amend', $fix);

        // Deleted by a later commit: still in the history.
        $this->git('rm', '-q', '.env.swp');
        $this->git('commit', '-qm', 'gone');
        [, $fix] = PushGuard::problem($this->dir, 'HEAD', 'origin');
        $this->assertStringStartsWith("git reset --soft {$first} && ", $fix);
        (new Process(['bash', '-c', explode('  (', $fix)[0]], $this->dir))->mustRun();
        $this->git('commit', '-qm', 'again', '--allow-empty');
        $this->assertNull(PushGuard::problem($this->dir, 'HEAD', 'origin'), 'the fix works');

        $this->assertSame(['a/.env.save', '.env', '#.env#'], PushGuard::copies(['a/.env.save', '.env', '.env.example', '#.env#', 'x.php']));
    }

    public function test_the_committed_gitignore_counts_not_the_one_in_the_folder(): void
    {
        $this->git('commit', '-qm', 'none', '--allow-empty');
        (new GitIgnore($this->dir))->add();   // not committed
        [$message, $fix] = PushGuard::problem($this->dir, 'HEAD', 'origin');
        $this->assertStringContainsString('.env.save', $message);
        $this->assertStringContainsString('composer server hooks gitignore', $fix);
        $this->assertNull(PushGuard::problem($this->dir, 'HEAD', 'origin', false));

        $this->git('add', '.gitignore');
        $this->git('commit', '-qm', 'lines');
        $this->assertNull(PushGuard::problem($this->dir, 'HEAD', 'origin'));

        // A project in a folder of a bigger repository: the rules of the root count.
        mkdir("{$this->dir}/app");
        $this->assertNull(PushGuard::problem("{$this->dir}/app", 'HEAD', 'origin'));
    }

    public function test_hooks_gitignore_adds_the_lines(): void
    {
        config(['server-kit.project' => $this->dir]);
        $this->artisan('server:hooks', ['action' => 'gitignore'])->expectsOutputToContain('Added to .gitignore: .env')->assertSuccessful();
        $this->artisan('server:hooks', ['action' => 'gitignore'])->expectsOutputToContain('already keeps')->assertSuccessful();
    }

    public function test_a_tracked_copy_fails(): void
    {
        Http::fake();
        file_put_contents("{$this->dir}/.env.save", 'x');
        $this->git('add', '-f', '.env.save');

        $result = $this->check();

        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString("git rm --cached '.env.save'", (string) $result->hint);
    }

    public function test_copies_on_the_server_are_found_by_name(): void
    {
        foreach (['.env' => 0640, '.env.example' => 0644, '.env.swo' => 0600, '#.env#' => 0600, '.env.bak' => 0644, '.env.old' => 0640] as $name => $mode) {
            file_put_contents("{$this->dir}/{$name}", self::SECRET);
            chmod("{$this->dir}/{$name}", $mode);
        }
        $server = $this->server(['path' => $this->dir]);
        $run = function () use ($server): Result {
            $script = new Process(['bash', '-c', "asroot() { \"\$@\"; }\n".(new EnvCopies)->command($server)]);
            $script->run();
            $this->assertStringNotContainsString(self::SECRET, $script->getOutput());

            return (new EnvCopies)->evaluate($server, new Output($script->getOutput()));
        };

        $result = $run();
        $this->assertSame(Status::Fail, $result->status);
        $this->assertEqualsCanonicalizing(['.env.swo', '#.env#', '.env.bak'], $result->details);
        foreach (['-- sudo rm -f ', "{$this->dir}/.env.swo", "{$this->dir}/#.env#", "-- sudo chmod o= {$this->dir}/.env.bak"] as $part) {
            $this->assertStringContainsString($part, (string) $result->hint);
        }

        array_map('unlink', ["{$this->dir}/.env.swo", "{$this->dir}/#.env#", "{$this->dir}/.env.bak"]);
        $this->assertSame(Status::Ok, $run()->status);
    }
}
