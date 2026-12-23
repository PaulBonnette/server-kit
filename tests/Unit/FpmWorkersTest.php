<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Setup's PHP-FPM sizing, run for real on a pretend /etc/php and /proc/meminfo. */
class FpmWorkersTest extends TestCase
{
    private string $dir;

    private const UBUNTU_POOL = <<<'INI'
    [www]
    user = www-data
    group = www-data
    listen = /run/php/php8.3-fpm.sock
    pm = dynamic
    pm.max_children = 5
    pm.start_servers = 2
    pm.min_spare_servers = 1
    pm.max_spare_servers = 3
    ;pm.process_idle_timeout = 10s;
    ;pm.max_requests = 500
    INI;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-fpm-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->dir.'/etc/php/8.3/fpm/pool.d', 0777, true);
        mkdir($this->dir.'/bin');
        file_put_contents($this->dir.'/etc/php/8.3/fpm/pool.d/www.conf', self::UBUNTU_POOL."\n");
        foreach (['systemctl' => "#!/bin/sh\necho \"\$@\" >> ".$this->dir."/systemctl.log\n", 'php-fpm8.3' => "#!/bin/sh\n[ -f ".$this->dir."/broken ] && { echo 'ERROR: bad pm value' >&2; exit 78; }\nexit 0\n"] as $name => $body) {
            file_put_contents("{$this->dir}/bin/{$name}", $body);
            chmod("{$this->dir}/bin/{$name}", 0755);
        }
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-r', $this->dir]))->run();
        parent::tearDown();
    }

    /** What setup's script does with a server of $mb MB of RAM. */
    private function run_(int $mb, array $fpm = [], bool $again = false): Process
    {
        file_put_contents($this->dir.'/meminfo', 'MemTotal:       '.($mb * 1024)." kB\nMemFree: 1 kB\n");
        $server = $this->server([], $fpm === [] ? [] : ['standards.php.fpm' => $fpm]);
        $script = str_replace(['/etc/php/', '/proc/meminfo'], [$this->dir.'/etc/php/', $this->dir.'/meminfo'], Provision::fpmWorkers($server));
        $p = new Process(['bash', '-c', "asroot() { \"\$@\"; }\nPATH={$this->dir}/bin:\$PATH\n".$script]);
        $p->run();

        return $p;
    }

    private function pool(): array
    {
        $conf = [];
        foreach (file($this->dir.'/etc/php/8.3/fpm/pool.d/www.conf', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^(pm[a-z._]*)\s*=\s*(.+)$/', $line, $m)) {
                $conf[$m[1]] = $m[2];
            }
        }

        return $conf;
    }

    /** What the sizing is meant to give: the share of the RAM for PHP over what a busy worker takes, 5 to 200. */
    private static function expected(int $mb, int $share = 50, int $worker = 40): array
    {
        $max = max(5, min(200, intdiv($mb * $share, 100 * $worker)));
        $start = max(1, min($max, (int) ceil($max / 4)));
        $min = max(1, min($start, intdiv($max, 8)));
        $maxSpare = max($start, min($max, (int) ceil($max / 3)));

        return ['pm' => 'dynamic', 'pm.max_children' => (string) $max, 'pm.start_servers' => (string) $start, 'pm.min_spare_servers' => (string) $min, 'pm.max_spare_servers' => (string) $maxSpare, 'pm.max_requests' => '500'];
    }

    public function test_the_workers_follow_the_ram(): void
    {
        foreach ([256 => 5, 512 => 6, 1024 => 12, 2048 => 25, 4096 => 51, 16384 => 200, 65536 => 200] as $mb => $workers) {
            file_put_contents($this->dir.'/etc/php/8.3/fpm/pool.d/www.conf', self::UBUNTU_POOL."\n");
            $p = $this->run_($mb);
            $this->assertSame(0, $p->getExitCode(), $p->getOutput().$p->getErrorOutput());
            $this->assertSame(self::expected($mb), $this->pool(), "{$mb} MB");
            $this->assertSame((string) $workers, $this->pool()['pm.max_children'], "{$mb} MB");
            $this->assertStringContainsString("PHP 8.3 runs up to {$workers} workers", $p->getOutput());
        }
    }

    public function test_a_second_run_changes_nothing_and_a_resize_changes_it(): void
    {
        $this->run_(2048);
        $before = file_get_contents($this->dir.'/etc/php/8.3/fpm/pool.d/www.conf');
        $second = $this->run_(2048);
        $this->assertStringContainsString('PHP 8.3 already runs up to 25 workers', $second->getOutput());
        $this->assertSame($before, file_get_contents($this->dir.'/etc/php/8.3/fpm/pool.d/www.conf'));

        $this->run_(4096);
        $this->assertSame('51', $this->pool()['pm.max_children']);
        $this->assertSame(1, substr_count($before, 'pm.max_children'), 'one line a setting, none added twice');
        $this->assertSame(1, substr_count((string) file_get_contents($this->dir.'/etc/php/8.3/fpm/pool.d/www.conf'), 'pm.max_requests'));
    }

    public function test_the_pool_is_reloaded_when_it_changed_and_not_otherwise(): void
    {
        $this->run_(2048);
        $this->assertStringContainsString('reload php8.3-fpm', (string) file_get_contents($this->dir.'/systemctl.log'));
        unlink($this->dir.'/systemctl.log');
        $this->run_(2048);
        $this->assertFileDoesNotExist($this->dir.'/systemctl.log');
    }

    public function test_a_fixed_number_and_other_settings_are_taken_from_config(): void
    {
        $this->run_(8192, ['max_children' => 12, 'max_requests' => 200]);
        $pool = $this->pool();
        $this->assertSame('12', $pool['pm.max_children']);
        $this->assertSame('200', $pool['pm.max_requests']);
        $this->assertSame('3', $pool['pm.start_servers']);
        $this->assertSame('4', $pool['pm.max_spare_servers']);

        file_put_contents($this->dir.'/etc/php/8.3/fpm/pool.d/www.conf', self::UBUNTU_POOL."\n");
        $this->run_(8192, ['memory_share' => 25, 'worker_mb' => 100]);
        $this->assertSame('20', $this->pool()['pm.max_children']);
    }

    public function test_a_config_that_fails_php_fpms_own_test_is_put_back(): void
    {
        touch($this->dir.'/broken');
        $before = file_get_contents($this->dir.'/etc/php/8.3/fpm/pool.d/www.conf');
        $p = $this->run_(2048);
        $this->assertSame(1, $p->getExitCode());
        $this->assertStringContainsString("error=PHP 8.3's new worker settings don't pass php-fpm's own test, so the old ones were kept: ERROR: bad pm value", $p->getOutput());
        $this->assertSame($before, file_get_contents($this->dir.'/etc/php/8.3/fpm/pool.d/www.conf'));
    }

    public function test_it_can_be_switched_off(): void
    {
        foreach ([['manage' => false], false] as $off) {
            $script = Provision::fpmWorkers($this->server([], ['standards.php.fpm' => $off]));
            $this->assertStringContainsString('left as they are', $script);
            $this->assertStringNotContainsString('pm.max_children', $script);
        }
        $this->assertNull(Provision::fpmSettings($this->server([], ['standards.php.fpm' => false])));
    }

    public function test_setup_runs_it_and_the_script_is_valid_bash(): void
    {
        $script = Provision::laravel($this->server());
        $this->assertStringContainsString('pm.max_children', $script);
        $p = new Process(['bash', '-n'], input: $script);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
    }

    public function test_odd_settings_are_kept_within_bounds(): void
    {
        $s = Provision::fpmSettings($this->server([], ['standards.php.fpm' => ['memory_share' => 500, 'worker_mb' => 1, 'max_children' => 99999, 'max_requests' => -5]]));
        $this->assertSame(['worker_mb' => 10, 'share' => 90, 'fixed' => 500, 'max_requests' => 0], $s);
    }
}
