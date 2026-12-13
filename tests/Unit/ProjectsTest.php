<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Composer\Projects;
use PHPUnit\Framework\TestCase;

class ProjectsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/sk-projects-'.getmypid();
        $this->project('ops', "SERVER_KIT_PROJECTS=../shop, ../blog   # the others\nSERVER_KIT_1_ALIAS=pi\n");
        $this->project('shop', "SERVER_KIT_1_ALIAS=website   # live\n");
        $this->project('blog', "SERVER_KIT_1_ALIAS=blog\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    private function project(string $name, string $env): void
    {
        @mkdir("{$this->root}/{$name}/vendor/paulbonnette/server-kit", 0777, true);
        touch("{$this->root}/{$name}/artisan");
        file_put_contents("{$this->root}/{$name}/.env", $env);
    }

    private function plan(string ...$rest): array
    {
        return Projects::plan("{$this->root}/ops", $rest);
    }

    public function test_a_server_of_another_project_runs_there(): void
    {
        $this->assertSame(['../shop' => ['deploy', 'website']], $this->plan('deploy', 'website'));
        $this->assertSame(['.' => ['ssh', 'pi']], $this->plan('ssh', 'pi'));
        $this->assertSame(['../blog' => ['branch', 'main', '--server=blog']], $this->plan('branch', 'main', '--server=blog'));
        $this->assertSame(['.' => ['health', 'pi'], '../shop' => ['health', 'website']], $this->plan('health', 'pi', 'website'));
        $this->assertSame(['.' => ['health', '--server=pi'], '../shop' => ['health', '--server=website']], $this->plan('health', '--server=pi,website'));
    }

    public function test_looking_covers_every_project_and_changing_does_not(): void
    {
        $this->assertSame(['.', '../shop', '../blog'], array_keys($this->plan('health', '--list')));
        $this->assertSame(['.'], array_keys($this->plan('setup')));
        $this->assertSame(['.'], array_keys($this->plan('health', '--json')));
    }

    public function test_two_projects_with_the_same_alias_are_refused(): void
    {
        $this->project('blog', "SERVER_KIT_1_ALIAS=website\n");
        $this->expectExceptionMessage('both have a server called website');
        $this->plan('health');
    }

    public function test_a_folder_without_server_kit_or_laravel_is_listed_too(): void
    {
        rmdir("{$this->root}/blog/vendor/paulbonnette/server-kit");
        unlink("{$this->root}/blog/artisan");
        file_put_contents("{$this->root}/ops/.env", "SERVER_KIT_PROJECTS=shop,blog\n");   // bare names: the folders beside ops

        $this->assertSame(['shop', 'blog'], array_keys($this->plan('health')), 'nothing of its own here to check');
        $this->assertSame(['blog' => ['deploy', 'blog']], $this->plan('deploy', 'blog'));
        $this->assertFalse(Projects::runsItself("{$this->root}/blog"));
        $this->assertTrue(Projects::runsItself("{$this->root}/shop"));

        $this->expectExceptionMessage('Say which server: composer server setup NAME, where NAME is one of website, blog.');
        $this->plan('setup');
    }

    public function test_a_folder_that_is_not_there_is_named(): void
    {
        file_put_contents("{$this->root}/ops/.env", "SERVER_KIT_PROJECTS=shoop\n");
        $this->expectExceptionMessage('lists shoop, and there is no such folder');
        $this->plan('health');
    }
}
