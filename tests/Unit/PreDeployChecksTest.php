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

    public function test_a_slow_command_reports_progress_with_what_it_printed_last_and_when_it_ended(): void
    {
        $dir = $this->folder(['composer.json' => json_encode(['extra' => ['server-kit' => ['before_deploy' => ['echo starting; sleep 2; echo halfway-there; sleep 2; echo finished']]]])]);
        $events = [];
        $steps = [];

        $failure = (new PreDeployChecks(sys_get_temp_dir()))
            ->onProgress(function (string $event, string $command, int $seconds, string $last) use (&$events) {
                $events[] = [$event, $command, $seconds, $last];
            })
            ->run(['folder' => $dir], 'auto', null, function (string $step) use (&$steps) {
                $steps[] = $step;
            });

        $this->assertNull($failure);
        $ticks = array_values(array_filter($events, fn ($e) => $e[0] === 'tick'));
        $this->assertGreaterThanOrEqual(3, count($ticks), 'a line of life every second or so');
        $this->assertSame('echo starting; sleep 2; echo halfway-there; sleep 2; echo finished', $ticks[0][1]);
        $this->assertContains('halfway-there', array_column($ticks, 3), 'shows the last thing it printed');
        $done = array_values(array_filter($events, fn ($e) => $e[0] === 'done'));
        $this->assertCount(1, $done);
        $this->assertGreaterThanOrEqual(3, $done[0][2]);
        $this->assertContains('making a clean copy of the code', $steps, 'even getting the code is announced');
    }

    public function test_a_failing_command_still_returns_its_output_and_no_done_event(): void
    {
        $dir = $this->folder(['composer.json' => json_encode(['extra' => ['server-kit' => ['before_deploy' => ['echo oops; exit 3']]]])]);
        $events = [];
        $failure = (new PreDeployChecks(sys_get_temp_dir()))
            ->onProgress(function (string $event) use (&$events) {
                $events[] = $event;
            })
            ->run(['folder' => $dir], 'auto', null, fn () => null);

        $this->assertSame('echo oops; exit 3', $failure['command']);
        $this->assertStringContainsString('oops', $failure['output']);
        $this->assertNotContains('done', $events);
    }

    public function test_the_middle_of_the_last_five_runs_is_what_to_expect(): void
    {
        $file = sys_get_temp_dir().'/sk-times-'.bin2hex(random_bytes(3)).'.json';
        $t = new \PaulBonnette\ServerKit\Deploy\CheckTimings($file);
        $this->assertNull($t->estimate('/p', 'php artisan test'));
        foreach ([60, 62, 300, 61, 59, 63] as $seconds) {
            $t->record('/p', 'php artisan test', $seconds);   // the 60 drops out; one odd run does not move the middle
        }
        $this->assertSame(62, $t->estimate('/p', 'php artisan test'));
        $this->assertNull($t->estimate('/other', 'php artisan test'), 'each project has its own times');
        $this->assertSame('a few seconds', \PaulBonnette\ServerKit\Deploy\CheckTimings::say(4));
        $this->assertSame('45 seconds', \PaulBonnette\ServerKit\Deploy\CheckTimings::say(44));
        $this->assertSame('about 3 minutes', \PaulBonnette\ServerKit\Deploy\CheckTimings::say(170));
        @unlink($file);
    }

    public function test_the_second_run_says_how_long_to_expect(): void
    {
        $file = sys_get_temp_dir().'/sk-times-'.bin2hex(random_bytes(3)).'.json';
        $dir = $this->folder(['composer.json' => json_encode(['extra' => ['server-kit' => ['before_deploy' => ['sleep 2']]]])]);
        $times = new \PaulBonnette\ServerKit\Deploy\CheckTimings($file);
        $run = function () use ($dir, $times) {
            $steps = [];
            (new PreDeployChecks($dir, $times))->run(['folder' => $dir], 'auto', null, function (string $s) use (&$steps) {
                $steps[] = $s;
            });

            return $steps;
        };

        $first = $run();
        $this->assertContains('first time checking this project here, so no time to expect yet: this run is timed, and the next one says how long it takes', $first);
        $this->assertNotNull($times->estimate($dir, 'sleep 2'));

        $second = $run();
        $this->assertContains('sleep 2 (usually a few seconds)', $second);
        $this->assertContains('these checks usually take a few seconds here', $second);
        @unlink($file);
    }

    public function test_a_project_that_asks_for_ci_can_deploy_without_it_when_told_to(): void
    {
        $dir = $this->folder(['composer.json' => json_encode(['extra' => ['server-kit' => ['before_deploy' => 'ci']]])]);
        $steps = [];
        $failure = (new PreDeployChecks($dir, new \PaulBonnette\ServerKit\Deploy\CheckTimings(sys_get_temp_dir().'/sk-t-'.bin2hex(random_bytes(3)))))
            ->skipCi()
            ->run(['folder' => $dir], 'auto', null, function (string $s) use (&$steps) {
                $steps[] = $s;
            });

        $this->assertNull($failure);
        $this->assertContains("!CI skipped (--skip-ci): nothing shows that this commit's tests passed", $steps);

        // Without the flag, 'ci' needs a git source to ask: a folder has none.
        $this->expectException(\RuntimeException::class);
        (new PreDeployChecks($dir))->run(['folder' => $dir], 'auto', null, fn () => null);
    }

    public function test_skip_tests_leaves_out_the_tests_and_says_so_while_a_failing_one_still_stops_a_normal_deploy(): void
    {
        $dir = $this->folder(['composer.json' => json_encode(['extra' => ['server-kit' => ['before_deploy' => ['echo the-slow-tests; exit 1']]]])]);
        $times = new \PaulBonnette\ServerKit\Deploy\CheckTimings(sys_get_temp_dir().'/sk-t-'.bin2hex(random_bytes(3)));

        $normal = (new PreDeployChecks($dir, $times))->run(['folder' => $dir], 'auto', null, fn () => null);
        $this->assertNotNull($normal, 'without the flag the failing tests stop the deploy');

        $steps = [];
        $skipped = (new PreDeployChecks($dir, $times))->skipTests()->run(['folder' => $dir], 'auto', null, function (string $s) use (&$steps) {
            $steps[] = $s;
        });
        $this->assertNull($skipped);
        $this->assertContains('!the checks this project lists in composer.json were skipped (--skip-tests): they are its tests. PHPStan and Pint still run', $steps);
        $this->assertNotContains('echo the-slow-tests; exit 1', $steps, 'never started');
    }
}
