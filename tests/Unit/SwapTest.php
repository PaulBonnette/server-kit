<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\Swap as SwapCheck;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Swap;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** The swap file: setup's script on a pretended server (swapon, mkswap and the disk are stand-ins), and what health says. */
class SwapTest extends TestCase
{
    private const GOOD = "MemTotal=2010000\nSwapTotal=2097148\nSwapFree=2097148\nfree=50000\nwaiting=0.00\nkilled=\n";

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-swap-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/bin", 0755, true);
        mkdir("{$this->dir}/etc/sysctl.d", 0755, true);
        mkdir("{$this->dir}/proc");
        file_put_contents("{$this->dir}/etc/fstab", 'LABEL=root / ext4 defaults 0 1');   // no new line at the end
        $this->proc();
        $this->stub('sudo', 'shift; exec "$@"');
        $this->stub('systemd-detect-virt', 'exit 1');
        $this->stub('systemd-escape', 'echo x.swap');
        $this->stub('systemctl', 'true');
        $this->stub('fallocate', "echo \"fallocate \$2\" >> {$this->dir}/ran; echo made > \"\$3\"");
        $this->stub('blkid', 'grep -q made "${@: -1}" && echo swap');
        foreach (['mkswap', 'swapon', 'sysctl'] as $name) {
            $this->stub($name, "echo {$name} \"\$@\" >> {$this->dir}/ran");
        }
        $this->disk(50000);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function stub(string $name, string $body): void
    {
        file_put_contents("{$this->dir}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$this->dir}/bin/{$name}", 0755);
    }

    private function disk(int $freeMb): void
    {
        $this->stub('df', "printf 'Filesystem M Used Available C M\\n/dev/vda1 60000 1 {$freeMb} 1%% /\\n'");
    }

    private function proc(int $memoryKb = 2010000, string $swaps = ''): void
    {
        file_put_contents("{$this->dir}/proc/meminfo", "MemTotal:       {$memoryKb} kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n");
        file_put_contents("{$this->dir}/proc/swaps", "Filename Type Size Used Priority\n{$swaps}");
    }

    private function web(mixed $swap = null): Server
    {
        $config = (array) config('server-kit');
        $config['standards']['resources']['swap'] = $swap;
        $config['servers'] = ['web' => ['host' => '203.0.113.9', 'user' => 'admin']];

        return (new ServerRepository($config))->find('web');
    }

    private function bash(string $script): string
    {
        $script = str_replace(['/etc/', '/proc/meminfo', '/proc/swaps', '/proc/pressure/memory', '/proc/uptime', '/swapfile'], ["{$this->dir}/etc/", "{$this->dir}/proc/meminfo", "{$this->dir}/proc/swaps", "{$this->dir}/proc/pressure", "{$this->dir}/proc/uptime", "{$this->dir}/swapfile"], $script);
        $process = new Process(['bash', '-c', "set -e\n{$script}\necho after"], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $process->mustRun();
        $this->assertStringEndsWith("after\n", $process->getOutput(), 'the rest of setup goes on');

        return $process->getOutput();
    }

    private function etc(string $file): string
    {
        return (string) @file_get_contents($this->dir.$file);
    }

    private function check(string $output, mixed $swap = null): Result
    {
        return (new SwapCheck)->evaluate($this->web($swap), new Output($output));
    }

    public function test_setup_makes_it_once_and_keeps_it(): void
    {
        $this->assertStringContainsString('made (2048 MB)', $this->bash(Swap::apply($this->web())));
        $this->assertSame('0600', substr(sprintf('%o', fileperms("{$this->dir}/swapfile")), -4));
        $this->assertSame("LABEL=root / ext4 defaults 0 1\n{$this->dir}/swapfile none swap sw,nofail 0 0\n", $this->etc('/etc/fstab'));
        $this->assertSame("vm.swappiness = 10\n", $this->etc(Swap::SYSCTL_FILE));
        $this->assertFileDoesNotExist("{$this->dir}/swapfile.new");

        // Again: it is there, and readable by others by mistake.
        $this->proc(swaps: "{$this->dir}/swapfile file 2097148 0 -2\n");
        chmod("{$this->dir}/swapfile", 0644);
        unlink("{$this->dir}/ran");
        $this->assertStringContainsString('swap already there (2.0 GB)', $this->bash(Swap::apply($this->web())));
        clearstatcache();
        $this->assertSame('0600', substr(sprintf('%o', fileperms("{$this->dir}/swapfile")), -4));
        $this->assertSame(1, substr_count($this->etc('/etc/fstab'), 'swapfile'));
        $this->assertSame('', $this->etc('/ran'), 'nothing made');

        // Switched off by someone: on again, not made again.
        $this->proc();
        $this->assertStringContainsString('switched on again', $this->bash(Swap::apply($this->web())));
        $this->assertStringNotContainsString('fallocate', $this->etc('/ran'));
    }

    public function test_the_size_follows_memory_disk_and_config(): void
    {
        foreach ([
            [980000, 50000, null, 'made (1024 MB)'],
            [450000, 50000, null, 'made (1024 MB)'],
            [16300000, 50000, null, 'made (2048 MB)'],
            [2010000, 15000, null, 'made (1500 MB)'],
            [2010000, 9000, null, 'no swap made: it may take a tenth'],
            [2010000, 50000, '4G', 'made (4096 MB)'],
            [2010000, 50000, '512M', 'made (512 MB)'],
            [2010000, 6000, '4G', 'more than half of the free disk space'],
            [2010000, 50000, false, 'no swap, as config/server-kit.php says'],
        ] as [$memory, $disk, $set, $says]) {
            @unlink("{$this->dir}/swapfile");
            $this->proc($memory);
            $this->disk($disk);
            $this->assertStringContainsString($says, $this->bash(Swap::apply($this->web($set))));
            $this->assertSame(str_starts_with($says, 'made'), is_file("{$this->dir}/swapfile"), $says);
        }
        foreach (['2 cats', '-1G', '0G', 2048, true] as $wrong) {
            $this->assertSame(Status::Fail, $this->check(self::GOOD, $wrong)->status);
        }
    }

    public function test_a_failure_leaves_nothing_behind_and_a_strangers_file_is_left_alone(): void
    {
        $this->stub('swapon', 'echo "swapon failed: Invalid argument" >&2; exit 255');
        $this->assertStringContainsString('step=! no swap made: swapon failed: Invalid argument', $this->bash(Swap::apply($this->web())));
        $this->assertFileDoesNotExist("{$this->dir}/swapfile");
        $this->assertStringNotContainsString('swapfile', $this->etc('/etc/fstab'));

        file_put_contents("{$this->dir}/swapfile", 'my notes');
        $this->assertStringContainsString("is there, but isn't swap", $this->bash(Swap::apply($this->web())));
        $this->assertSame('my notes', $this->etc('/swapfile'));
        unlink("{$this->dir}/swapfile");

        $this->stub('systemd-detect-virt', 'exit 0');
        $this->assertSame("after\n", $this->bash(Swap::apply($this->web())), 'a container');
    }

    public function test_what_health_reads(): void
    {
        file_put_contents("{$this->dir}/swapfile", 'made');
        chmod("{$this->dir}/swapfile", 0644);
        $this->proc(swaps: "{$this->dir}/swapfile file 2097148 0 -2\n/dev/zram0 partition 1000 0 100\n");
        $this->stub('journalctl', 'echo "1798000000.123456 web kernel: Out of memory: Killed process 912 (mysqld) total-vm:1822096kB, anon-rss:1kB"');
        file_put_contents("{$this->dir}/proc/pressure", "some avg10=0.00 avg60=0.00 avg300=1.25 total=12345678\nfull avg10=0.00 avg60=0.00 avg300=0.00 total=999\n");
        file_put_contents("{$this->dir}/proc/uptime", "90000.55 1.00\n");
        $read = "asroot() { \"\$@\"; }\n".Swap::read();
        $p = (new Output($this->bash($read)))->pairs();
        $this->assertSame('2010000', $p['MemTotal']);
        $this->assertSame('50000', $p['free']);
        $this->assertSame("{$this->dir}/swapfile", $p['readable']);
        $this->assertSame("{$this->dir}/swapfile", $p['temporary']);
        $this->assertSame('1798000000 mysqld', $p['killed']);
        $this->assertSame(['12345678', '90000'], [$p['waited'], $p['up']]);

        chmod("{$this->dir}/swapfile", 0600);
        file_put_contents("{$this->dir}/etc/fstab", "\n{$this->dir}/swapfile none swap sw 0 0\n", FILE_APPEND);
        $p = (new Output($this->bash($read)))->pairs();
        $this->assertArrayNotHasKey('readable', $p);
        $this->assertArrayNotHasKey('temporary', $p);
    }

    public function test_waiting_since_the_reboot_shows_what_happened_when_nobody_looked(): void
    {
        $day = 86400;
        foreach ([
            [4, 12 * $day, Status::Ok, '2 GB, 0% used. Healthy usage', 'short of memory 4 s in 12 days, nothing stopped in 7 days'],
            [3 * 3600, 12 * $day, Status::Warn, '2 GB, 0% used. Short of memory 3 hours in 12 days', null],
            [863, $day, Status::Ok, '2 GB, 0% used. Healthy usage', 'short of memory 14 minutes in 24 hours, nothing stopped in 7 days'],
            [864, $day, Status::Warn, '2 GB, 0% used. Short of memory 14 minutes in 24 hours', null],
            [600, 7200, Status::Ok, '2 GB, 0% used. Healthy so far', 'short of memory 10 minutes in 2 hours, nothing stopped in 7 days'],
        ] as [$waited, $up, $status, $says, $detail]) {
            $result = $this->check(self::GOOD.'waited='.($waited * 1_000_000)."\nup={$up}\n");
            $this->assertSame([$status, $says], [$result->status, $result->message]);
            $this->assertSame($detail === null ? [] : [$detail], $result->details);
        }
        $this->assertSame(['nothing stopped in 7 days'], $this->check(self::GOOD."waited=\nup=90000\n")->details, 'a kernel that does not count it');
    }

    public function test_what_health_says(): void
    {
        $this->assertSame('2 GB, 0% used. Healthy usage', $this->check(self::GOOD)->message);
        $none = str_replace(['SwapTotal=2097148', 'SwapFree=2097148'], ['SwapTotal=0', 'SwapFree=0'], self::GOOD);
        $big = str_replace('2010000', '4010000', $none);
        $this->assertSame([Status::Ok, 'none, not needed (4 GB of memory)'], [$this->check($big)->status, $this->check($big)->message]);
        $this->assertSame(Status::Warn, $this->check($big, '4G')->status, 'asked for in the config');
        $this->assertSame([Status::Ok, "none, 'swap' is false in config/server-kit.php"], [$this->check($none, false)->status, $this->check($none, false)->message]);
        $this->assertSame(Status::Skip, $this->check("container=yes\n{$none}")->status);

        $missing = 'none. Linux may stop the database if memory runs out';
        foreach ([
            [$none, $missing, '--only=base --no-upgrade'],
            ["pi=yes\n{$none}", $missing, '--only=app'],
            [str_replace('free=50000', 'free=5000', $none), $missing, 'first free disk space, up to 10 GB'],
            [self::GOOD."readable=/swapfile\n", '2 GB, 0% used. Others can read /swapfile', '--only=base'],
            [self::GOOD."temporary=/swapfile\n", '2 GB, 0% used. /swapfile is gone after a reboot', '--only=base'],
            [str_replace('SwapFree=2097148', 'SwapFree=100000', self::GOOD), '2 GB, 95% used. Almost full', 'more memory'],
            [str_replace('waiting=0.00', 'waiting=23.40', self::GOOD), '2 GB, 0% used. Short of memory now', 'ps aux'],
        ] as [$output, $says, $fix]) {
            $result = $this->check($output);
            $this->assertSame([Status::Warn, $says], [$result->status, $result->message]);
            $this->assertStringContainsString($fix, (string) $result->hint);
        }
    }

    public function test_the_most_serious_problem_is_on_the_line_and_every_repair_is_offered(): void
    {
        $result = $this->check(str_replace(['killed=', 'waiting=0.00', 'SwapFree=2097148'], ['killed=1798000000 mysqld', 'waiting=23.40', 'SwapFree=100000'], self::GOOD)."readable=/swapfile\n");
        $this->assertMatchesRegularExpression('/^2 GB, 95% used\. Out of memory \w+ \d+, \d\d:\d\d: mysqld stopped$/', $result->message);
        $this->assertSame(['short of memory now', 'almost full', 'others can read /swapfile'], $result->details);
        $this->assertCount(2, explode("\n", (string) $result->hint));
        $this->assertStringContainsString('ps aux', (string) $result->hint);
        $this->assertStringContainsString('--only=base', (string) $result->hint);
    }
}
