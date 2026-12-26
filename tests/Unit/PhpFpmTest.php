<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\PhpFpm;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class PhpFpmTest extends TestCase
{
    private function read(string $lines): Result
    {
        return (new PhpFpm)->evaluate($this->server(), new Output($lines));
    }

    public function test_it_applies_to_laravel_servers_only_and_the_command_is_valid_bash(): void
    {
        $check = new PhpFpm;
        $this->assertTrue($check->applies($this->server()));
        $this->assertFalse($check->applies($this->server(['type' => 'pi-python', 'path' => '/home/pi/x'])));
        $p = new Process(['bash', '-n'], input: (string) $check->command($this->server()));
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
    }

    public function test_a_quiet_server_passes_and_says_what_it_has(): void
    {
        $result = $this->read("units=1\nmem_kb=2048000\nversion=8.3\nmax_8_3=5\npm_8_3=dynamic\nworkers_8_3=3\nrss_kb_8_3=40960\nreached_8_3=0\ntimed_8_3=0\ncrashed_8_3=0\n");
        $this->assertSame(Status::Ok, $result->status, $result->message);
        $this->assertStringContainsString('PHP 8.3: 3 of 5 workers, ~40 MB each', $result->message);
    }

    public function test_running_out_of_workers_warns_then_fails_and_says_what_memory_allows(): void
    {
        // 2 GB RAM, 40 MB a worker: about 35 workers fit in 70% of it, and the pool has 5.
        $base = "units=1\nmem_kb=2048000\nversion=8.3\nmax_8_3=5\nworkers_8_3=5\nrss_kb_8_3=40960\ntimed_8_3=0\ncrashed_8_3=0\n";
        $few = $this->read($base."reached_8_3=3\n");
        $this->assertSame(Status::Warn, $few->status);
        $this->assertStringContainsString('ran out of workers 3 times in the last 24h (pm.max_children is 5)', $few->message);
        $this->assertStringContainsString('about 35 workers of ~40 MB fit', (string) $few->hint);
        $this->assertStringContainsString('composer server setup web', (string) $few->hint);
        $this->assertStringContainsString('standards.php.fpm.max_children', (string) $few->hint);

        $many = $this->read($base."reached_8_3=200\n");
        $this->assertSame(Status::Fail, $many->status);
    }

    public function test_when_memory_is_the_limit_it_says_so_instead_of_asking_for_more_workers(): void
    {
        // 512 MB RAM, 60 MB a worker: 5 fit in 70%, and the pool has 5 already.
        $result = $this->read("units=1\nmem_kb=512000\nversion=8.3\nmax_8_3=5\nworkers_8_3=5\nrss_kb_8_3=61440\nreached_8_3=4\ntimed_8_3=0\ncrashed_8_3=0\n");
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('memory is the limit', (string) $result->hint);
        $this->assertStringContainsString('add RAM', (string) $result->hint);
    }

    public function test_more_workers_than_the_memory_holds_is_a_warning_before_it_happens(): void
    {
        $result = $this->read("units=1\nmem_kb=1024000\nversion=8.3\nmax_8_3=50\nworkers_8_3=2\nrss_kb_8_3=51200\nreached_8_3=0\ntimed_8_3=0\ncrashed_8_3=0\n");
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('if all 50 workers get busy they use about 2500 MB of this server\'s 1000 MB', $result->message);
        $this->assertStringContainsString('Lower pm.max_children to about 14', (string) $result->hint);
        $this->assertStringContainsString('standards.php.fpm', (string) $result->hint);
    }

    public function test_slow_requests_and_crashes_are_reported(): void
    {
        $result = $this->read("units=1\nmem_kb=4096000\nversion=8.3\nmax_8_3=20\nworkers_8_3=2\nrss_kb_8_3=30720\nreached_8_3=0\ntimed_8_3=2\ncrashed_8_3=3\n");
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('2 requests were stopped for taking too long', $result->message);
        $this->assertStringContainsString('a worker crashed 3 times', $result->message);
    }

    public function test_two_php_versions_are_each_judged(): void
    {
        $result = $this->read("units=1\nmem_kb=4096000\nversion=8.2\nmax_8_2=5\nworkers_8_2=1\nrss_kb_8_2=30720\nreached_8_2=0\ntimed_8_2=0\ncrashed_8_2=0\nversion=8.4\nmax_8_4=5\nworkers_8_4=5\nrss_kb_8_4=30720\nreached_8_4=2\ntimed_8_4=0\ncrashed_8_4=0\n");
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('PHP 8.4 ran out of workers', $result->message);
        $this->assertStringNotContainsString('PHP 8.2 ran out', $result->message);
    }

    public function test_no_php_fpm_running_is_a_failure_and_no_sudo_is_a_skip(): void
    {
        $this->assertSame(Status::Fail, $this->read("units=0\n")->status);
        $this->assertSame(Status::Skip, $this->read("sudo: a password is required\nunits=1\n")->status);
    }

    public function test_idle_workers_are_not_taken_for_busy_ones(): void
    {
        // Idle workers are ~7 MB, but a busy Laravel worker needs 40 MB or more: 7.7 GB RAM fits 131, not 800.
        $result = $this->read("units=1\nmem_kb=7720128\nversion=8.5\nmax_8_5=5\nworkers_8_5=2\nrss_kb_8_5=6768\nreached_8_5=3\ntimed_8_5=0\ncrashed_8_5=0\n");
        $this->assertStringContainsString('about 131 workers of ~40 MB fit', (string) $result->hint);
    }
}
