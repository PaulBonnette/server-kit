<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Deploy\CiStatus;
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

    public function test_the_projects_composer_json_has_the_last_word(): void
    {
        $this->assertFalse(PreDeployChecks::declared($this->folder(['composer.json' => '{}'])));
        $this->assertSame(['sh check.sh'], PreDeployChecks::declared($this->folder(['composer.json' => '{"extra":{"server-kit":{"before_deploy":["sh check.sh"]}}}'])));

        $dir = $this->folder(['composer.json' => '{"extra":{"server-kit":{"before_deploy":["echo mine; exit 3"]}}}']);
        $steps = [];
        $failure = (new PreDeployChecks($dir))->run(['folder' => $dir], ['echo from config'], null, function (string $s) use (&$steps) { $steps[] = $s; });
        $this->assertSame('echo mine; exit 3', $failure['command']);
        $this->assertSame('mine', $failure['output']);
        $this->assertNotContains('composer install --no-interaction --prefer-dist --no-progress', $steps);
    }

    public function test_ci_is_asked_for_by_name_or_with_the_jobs_that_must_have_run(): void
    {
        $this->assertSame([], PreDeployChecks::ciRequired('ci'));
        $this->assertSame(['tests'], PreDeployChecks::ciRequired(['ci' => ['tests']]));
        $this->assertNull(PreDeployChecks::ciRequired('auto'));
        $this->assertNull(PreDeployChecks::ciRequired(['php artisan test']));
    }

    public function test_only_a_commit_that_passed_ci_may_be_deployed(): void
    {
        $job = fn (string $name, string $state) => ['name' => $name, 'state' => $state];

        $this->assertNull(CiStatus::problem([$job('tests', 'success'), $job('docs', 'skipped')], ['tests']));
        $this->assertStringContainsString('no CI results', CiStatus::problem([]));
        $this->assertStringContainsString('failed: tests', CiStatus::problem([$job('tests', 'failure'), $job('lint', 'pending')]));
        $this->assertStringContainsString('still running', CiStatus::problem([$job('tests', 'pending')]));
        $this->assertStringContainsString('did not run phpstan', CiStatus::problem([$job('tests', 'success')], ['phpstan']));
        $this->assertStringContainsString('skipped', CiStatus::problem([$job('tests', 'skipped')]));
    }
}
