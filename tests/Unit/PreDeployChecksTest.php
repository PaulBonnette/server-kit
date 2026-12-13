<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Deploy\PreDeployChecks;
use PaulBonnette\ServerKit\Tests\TestCase;

class PreDeployChecksTest extends TestCase
{
    private function folder(array $files): string
    {
        $dir = sys_get_temp_dir().'/sk-predeploy-'.bin2hex(random_bytes(4));
        mkdir($dir);
        foreach ($files as $name => $content) {
            file_put_contents("{$dir}/{$name}", $content);
        }

        return $dir;
    }

    public function test_auto_runs_what_the_project_is_set_up_for(): void
    {
        $this->assertSame([], PreDeployChecks::commands('auto', $this->folder([])));
        $this->assertSame(['php artisan test'], PreDeployChecks::commands('auto', $this->folder(['phpunit.xml' => ''])));
        $this->assertCount(2, PreDeployChecks::commands('auto', $this->folder(['phpunit.xml' => '', 'phpstan.neon' => ''])));
    }

    public function test_a_list_is_run_as_given_and_null_runs_nothing(): void
    {
        $dir = $this->folder(['phpunit.xml' => '']);
        $this->assertSame(['make check'], PreDeployChecks::commands(['make check'], $dir));
        $this->assertSame([], PreDeployChecks::commands(null, $dir));
    }

    public function test_the_checks_do_not_see_this_projects_environment(): void
    {
        putenv('DB_DATABASE=production');
        $env = PreDeployChecks::cleanEnvironment();
        putenv('DB_DATABASE');

        $this->assertFalse($env['DB_DATABASE']);
        $this->assertArrayNotHasKey('HOME', $env);
    }
}
