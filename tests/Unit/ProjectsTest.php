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

    public function test_a_project_without_server_kit_says_how_to_fix_it(): void
    {
        rmdir("{$this->root}/blog/vendor/paulbonnette/server-kit");
        $this->expectExceptionMessage("../blog doesn't have server-kit. Install it there");
        $this->plan('health');
    }
}
