<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\Deployed;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** deployed: the server has the latest of its branch on this project's origin. */
class DeployedTest extends TestCase
{
    private string $project;

    private string $origin;

    /** @var list<string> commits on origin, oldest first */
    private array $commits = [];

    protected function setUp(): void
    {
        parent::setUp();
        $base = sys_get_temp_dir().'/server-kit-deployed-'.getmypid();
        (new Process(['rm', '-rf', $base]))->run();
        $this->origin = "{$base}/acme/shop.git";
        $this->project = "{$base}/project";
        $git = fn (array $args, string $in) => $this->git($args, $in);
        @mkdir($this->origin, 0755, true);
        @mkdir($this->project, 0755, true);
        $git(['init', '-q', '--bare', '-b', 'main'], $this->origin);
        $git(['init', '-q', '-b', 'main'], $this->project);
        $git(['remote', 'add', 'origin', $this->origin], $this->project);
        foreach ([1, 2, 3] as $n) {
            $git(['commit', '-q', '--allow-empty', '-m', "c{$n}"], $this->project);
            $this->commits[] = trim($git(['rev-parse', 'HEAD'], $this->project)->getOutput());
        }
        $git(['push', '-q', 'origin', 'main'], $this->project);
        $this->app->setBasePath($this->project);
        (new \ReflectionProperty(Deployed::class, 'origin'))->setValue(null, []);
    }

    private function git(array $args, ?string $in = null): Process
    {
        return tap(new Process(['git', ...$args], $in ?? $this->project, ['GIT_AUTHOR_NAME' => 't', 'GIT_AUTHOR_EMAIL' => 't@example.com', 'GIT_COMMITTER_NAME' => 't', 'GIT_COMMITTER_EMAIL' => 't@example.com']))->mustRun();
    }

    /** Commit a composer.lock with these packages and dev packages, push it; its commit. */
    private function lock(array $packages, array $dev): string
    {
        $lock = ['packages' => array_map(fn ($p) => ['name' => $p, 'version' => '1.0'], $packages), 'packages-dev' => array_map(fn ($p) => ['name' => $p, 'version' => '1.0'], $dev)];
        file_put_contents("{$this->project}/composer.lock", json_encode($lock, JSON_PRETTY_PRINT));
        $this->git(['add', 'composer.lock']);
        $this->git(['commit', '-q', '-m', 'lock']);
        $this->git(['push', '-q', 'origin', 'main']);
        (new \ReflectionProperty(Deployed::class, 'origin'))->setValue(null, []);

        return trim($this->git(['rev-parse', 'HEAD'])->getOutput());
    }

    public function test_commits_that_only_change_development_packages_dont_count(): void
    {
        $deployed = $this->lock(['laravel/framework'], ['phpunit/phpunit']);
        $this->lock(['laravel/framework'], ['phpunit/phpunit', 'paulbonnette/server-kit']);

        $result = $this->check($deployed);
        $this->assertSame(Status::Ok, $result->status, $result->message);
        $this->assertStringContainsString('only changed development packages since', $result->message);

        $this->lock(['laravel/framework', 'guzzlehttp/guzzle'], ['phpunit/phpunit', 'paulbonnette/server-kit']);
        $this->assertSame(Status::Warn, $this->check($deployed)->status, 'a production package changed');

        file_put_contents("{$this->project}/routes.php", '<?php');
        $this->git(['add', 'routes.php']);
        $this->git(['commit', '-q', '-m', 'code']);
        $this->git(['push', '-q', 'origin', 'main']);
        $this->assertFalse(Deployed::onlyDevPackages($deployed, trim($this->git(['rev-parse', 'HEAD'])->getOutput())), 'code changed');
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', dirname($this->project)]))->run();
        parent::tearDown();
    }

    private function check(string $commit, string $remote = 'git@github.com-shop:acme/shop.git'): Result
    {
        return (new Deployed)->evaluate(new Server('web', '203.0.113.9', path: '/var/www/shop'), new Output("commit={$commit}\nremote={$remote}"));
    }

    public function test_the_latest_commit_is_ok(): void
    {
        $result = $this->check($this->commits[2]);

        $this->assertSame(Status::Ok, $result->status, $result->message);
        $this->assertSame('up to date: '.substr($this->commits[2], 0, 7).', the same as main on origin', $result->message);
    }

    public function test_behind_warns_with_how_many_and_how_to_fix_it(): void
    {
        $result = $this->check($this->commits[0]);

        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringStartsWith('out of date: ', $result->message);
        $this->assertStringContainsString('is 2 commits behind main on origin', $result->message);
        $this->assertSame('Deploy it: composer server deploy web', $result->hint);
    }

    public function test_skipped_before_a_deploy_and_for_another_projects_server(): void
    {
        $this->assertSame(Status::Skip, $this->check('')->status);
        $other = $this->check($this->commits[0], 'https://github.com/acme/blog.git');
        $this->assertSame(Status::Skip, $other->status);
        $this->assertStringContainsString('runs acme/blog, not this project', $other->message);
    }

    public function test_the_same_repository_whatever_the_url(): void
    {
        foreach (['https://github.com/Acme/Shop.git', 'git@github.com:acme/shop.git', 'git@github.com-deploy-shop:acme/shop', 'ssh://git@gitlab.com/acme/shop.git/'] as $url) {
            $this->assertSame('acme/shop', Deployed::repo($url), $url);
        }
    }
}
