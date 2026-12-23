<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Console\WorkersCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class WorkersCommandTest extends TestCase
{
    private function report(array $sizes, int $ramMb = 2048, int $current = 40, int $share = 25): string
    {
        return implode("\n", (new WorkersCommand)->report('shop', $sizes, $ramMb, $current, $share));
    }

    public function test_big_workers_get_a_number_for_the_config_and_what_it_means_for_the_pool(): void
    {
        $out = $this->report([52.0, 71.4, 60.2, 66.0]);

        $this->assertStringContainsString('4 PHP workers running, using 52 to 72 MB each (average 62 MB)', $out);
        $this->assertStringContainsString('Setup assumes 40 MB a worker. Use 75 MB', $out);
        $this->assertStringContainsString("['worker_mb' => 75]", $out);
        $this->assertStringContainsString('gets 6 workers (now 12)', $out, '25% of 2 GB: 512 MB / 75 = 6');
        $this->assertStringContainsString('composer server setup shop', $out);
    }

    public function test_a_fitting_number_is_left_alone_and_few_workers_say_to_measure_again_when_busy(): void
    {
        $out = $this->report([38.0, 41.0, 39.0]);
        $this->assertStringContainsString('✓', $out);
        $this->assertStringContainsString('worker_mb is 40 MB: it fits', $out);
        $this->assertStringNotContainsString('Use', $out);

        $this->assertStringContainsString('run this again while the site is busy', $this->report([30.0]));
        $this->assertStringContainsString('1 PHP worker running', $this->report([30.0]));
    }

    public function test_no_workers_is_a_failure_with_what_to_do(): void
    {
        $out = $this->report([]);
        $this->assertStringContainsString('✗', $out);
        $this->assertStringContainsString('no PHP-FPM workers are running', $out);
        $this->assertStringContainsString('systemctl start', $out);
    }

    public function test_the_server_script_prints_a_worker_line_for_each_worker_and_the_ram(): void
    {
        $dir = sys_get_temp_dir().'/sk-workers-'.bin2hex(random_bytes(4));
        mkdir("{$dir}/bin", 0777, true);
        // ps lists two workers (and the awk's own line); the "root" files stand in for /proc
        file_put_contents("{$dir}/bin/ps", "#!/bin/sh\necho '  101 php-fpm: pool www'\necho '  102 php-fpm: pool www'\necho '  900 awk /php-fpm: pool/'\n");
        file_put_contents("{$dir}/bin/sudo", "#!/bin/sh\nshift\nexec \"\$@\"\n");
        chmod("{$dir}/bin/ps", 0755);
        chmod("{$dir}/bin/sudo", 0755);

        $p = new Process(['bash', '-c', str_replace('/proc/$pid/smaps_rollup', "{$dir}/smaps-\$pid", WorkersCommand::script())], null, ['PATH' => "{$dir}/bin:/usr/bin:/bin"]);
        file_put_contents("{$dir}/smaps-101", "Rss: 90000 kB\nPss: 52000 kB\n");
        file_put_contents("{$dir}/smaps-102", "Pss: 61000 kB\n");
        $p->run();
        (new Process(['rm', '-rf', $dir]))->run();

        $this->assertStringContainsString("worker=101|52000\nworker=102|61000\n", $p->getOutput());
        $this->assertStringNotContainsString('worker=900', $p->getOutput());
        $this->assertMatchesRegularExpression('/ram_kb=\d+/', $p->getOutput());
    }
}
