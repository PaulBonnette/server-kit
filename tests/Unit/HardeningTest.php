<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Health\Checks\HardeningCheck;
use PaulBonnette\ServerKit\Health\Checks\Scheduler;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Setup\Hardening;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** The settings from the CIS list: setup's script on a pretended /etc, and what health makes of a server. */
class HardeningTest extends TestCase
{
    private const GOOD = "x11forwarding=no\nlogingracetime=60\nallowagentforwarding=no\nclientaliveinterval=60\nclientalivecountmax=2\nmacs=umac-128-etm@openssh.com,hmac-sha2-256\nsend_redirects=0\nsecure_redirects=0\ncore=|/bin/false\nsuid_dumpable=0\n";

    private const FSTAB = "LABEL=root / ext4 defaults 0 1\n#tmpfs /dev/shm tmpfs defaults 0 0\n";

    private string $dir;

    private string $kernelAsRoot = '"$@"';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-hard-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/bin", 0755, true);
        mkdir("{$this->dir}/etc/ssh/sshd_config.d", 0755, true);
        mkdir("{$this->dir}/etc/cron.d", 0755, true);
        mkdir("{$this->dir}/etc/sysctl.d");
        mkdir("{$this->dir}/proc");
        file_put_contents("{$this->dir}/etc/ssh/sshd_config", "Include /etc/ssh/sshd_config.d/*.conf\n");
        file_put_contents("{$this->dir}/etc/crontab", "# x\n");
        chmod("{$this->dir}/etc/crontab", 0644);
        file_put_contents("{$this->dir}/proc/modules", "sctp 400000 4 - Live 0x0\nhfs 60000 0 - Live 0x0\n");
        foreach (Hardening::KERNEL as $path => [, , $value]) {
            foreach (str_contains($path, '*') ? ['all', 'default', 'eth0', 'lo'] : [''] as $card) {
                $this->kernel(str_replace('*', $card, $path), $card === 'lo' ? 1 - min(1, $value) : $value);   // lo is never right
            }
        }
        $this->mounted('rw,nosuid,nodev,noexec');
        file_put_contents("{$this->dir}/etc/fstab", self::FSTAB);
        $this->stub('sudo', 'shift; exec "$@"');
        $this->stub('findmnt', "echo findmnt \"\$@\" >> {$this->dir}/ran");
        $this->stub('systemd-detect-virt', 'exit 1');
        $this->stub('mount', "echo mount \"\$@\" >> {$this->dir}/ran");
        foreach (['systemctl', 'service', 'sysctl', 'sshd'] as $name) {
            $this->stub($name, "echo {$name} \"\$@\" >> {$this->dir}/ran");
        }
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

    private function mounted(string $options): void
    {
        file_put_contents("{$this->dir}/proc/mounts", "/dev/vda1 / ext4 rw 0 0\ntmpfs /dev/shm tmpfs {$options} 0 0\n");
    }

    private function kernel(string $path, int $value): void
    {
        @mkdir(dirname("{$this->dir}/proc/sys/{$path}"), 0755, true);
        file_put_contents("{$this->dir}/proc/sys/{$path}", "{$value}\n");
    }

    /** What health says after reading the pretended server. */
    private function health(): Result
    {
        $script = str_replace(['/proc/sys/$1', '/proc/self/mounts', Hardening::UFW_FILE], ["{$this->dir}/proc/sys/\$1", "{$this->dir}/proc/mounts", $this->dir.Hardening::UFW_FILE], "asroot() { {$this->kernelAsRoot}; }; ".Hardening::read());
        $process = new Process(['bash', '-c', $script], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $process->mustRun();
        preg_match_all('~^(?:(?:kernel|fs|net)/|shm=).*$~m', $process->getOutput(), $m);
        $this->assertCount(count(Hardening::KERNEL) + 1, $m[0]);
        $ufw = str_contains($process->getOutput(), 'ufw_martians=off') ? "\nufw_martians=off" : '';

        return $this->check(self::GOOD.implode("\n", $m[0]).$ufw);
    }

    private function setUpServer(): string
    {
        $script = str_replace([' /etc/', '=/etc/fstab', '"/etc/', '/proc/self/mounts', '/proc/modules', '/proc/sys/$1', '/usr/lib/systemd/systemd-sysctl'], [" {$this->dir}/etc/", "={$this->dir}/etc/fstab", "\"{$this->dir}/etc/", "{$this->dir}/proc/mounts", "{$this->dir}/proc/modules", "{$this->dir}/proc/sys/\$1", 'sysctl systemd'], Hardening::apply());
        $script = str_replace("[[:space:]]+{$this->dir}", '[[:space:]]+', $script);
        $process = new Process(['bash', '-c', $script], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $process->mustRun();

        return $process->getOutput();
    }

    private function etc(string $file): string
    {
        return (string) @file_get_contents($this->dir.$file);
    }

    private function check(string $output): Result
    {
        return (new HardeningCheck)->evaluate($this->server(), new Output($output));
    }

    public function test_setup_writes_the_settings_once(): void
    {
        $said = $this->setUpServer();
        $this->assertStringContainsString("ssh_changed=yes\n", $said);
        $this->assertStringContainsString('step=hardened: ', $said);
        $this->assertSame(Hardening::sshSettings(), $this->etc(Hardening::SSH_FILE));
        $this->assertSame(Hardening::sysctlSettings(), $this->etc(Hardening::SYSCTL_FILE));

        $modules = $this->etc(Hardening::MODULES_FILE);
        $this->assertStringContainsString("\ninstall cramfs /bin/false\nblacklist cramfs\n", $modules);
        $this->assertStringContainsString("\ninstall hfs /bin/false\n", $modules, 'loaded, but nothing uses it');
        $this->assertStringNotContainsString('sctp', $modules, 'in use: left alone');
        $this->assertStringContainsString('step=! kernel module sctp is in use', $said);

        $this->assertSame('0600', substr(sprintf('%o', fileperms("{$this->dir}/etc/crontab")), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms("{$this->dir}/etc/cron.d")), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms("{$this->dir}/etc/ssh/sshd_config")), -4));
        $this->assertStringNotContainsString('usb-storage', $modules, 'a real machine may start from a USB disk');
        $ran = $this->etc('/ran');
        $this->assertLessThan(strpos($ran, 'systemctl reload ssh'), strpos($ran, 'sshd -t'), 'tested before it takes effect');
        $this->assertLessThan(strpos($ran, 'sysctl systemd'), strpos($ran, 'systemctl disable --now apport'), 'apport switches dumps on when it starts or stops');

        unlink("{$this->dir}/ran");
        $this->assertStringNotContainsString('ssh_changed', $this->setUpServer());
        $this->assertStringNotContainsString('reload ssh', $this->etc('/ran'), 'nothing new for SSH');
    }

    public function test_setup_writes_the_kernel_settings_that_are_too_loose_and_no_other(): void
    {
        $this->assertSame(Status::Ok, $this->health()->status);
        $this->kernel('kernel/randomize_va_space', 0);
        $this->kernel('kernel/kptr_restrict', 2);   // stricter
        $this->kernel('net/ipv6/conf/eth0/accept_redirects', 1);
        $result = $this->health();
        $this->assertSame('not as safe as it can be: network, kernel', $result->message);
        $this->assertSame(['network: it takes IPv6 routes from others (accept_redirects)', 'kernel: programs are always at the same place in memory (randomize_va_space)'], $result->details);

        file_put_contents("{$this->dir}/etc/sysctl.d/99-mine.conf", "net/ipv6/conf/eth0/accept_redirects=1\nkernel.kptr_restrict = 2\n");
        file_put_contents("{$this->dir}/etc/sysctl.d/10-first.conf", "kernel.randomize_va_space = 0\n");
        $said = $this->setUpServer();
        $wanted = Hardening::sysctlSettings()."kernel.randomize_va_space = 2\n"
            ."net.ipv6.conf.all.accept_redirects = 0\nnet.ipv6.conf.default.accept_redirects = 0\n-net.ipv6.conf.*.accept_redirects = 0\n";
        $this->assertSame($wanted, $this->etc(Hardening::SYSCTL_FILE));
        $this->assertStringContainsString('99-mine.conf sets net.ipv6.conf.*.accept_redirects too, and is read later', $said);
        $this->assertSame(1, substr_count($said, 'is read later'), 'not for a file that is read before, nor a setting that is all right');

        // In force now: the next setup keeps them.
        $this->kernel('kernel/randomize_va_space', 2);
        $this->kernel('net/ipv6/conf/eth0/accept_redirects', 0);
        $this->assertStringNotContainsString('is read later', $this->setUpServer());
        $this->assertSame($wanted, $this->etc(Hardening::SYSCTL_FILE));
        $this->assertSame(Status::Ok, $this->health()->status);
    }

    public function test_no_programs_from_shared_memory_now_and_after_a_restart(): void
    {
        $this->mounted('rw,nosuid,nodev,inode64');
        $this->assertSame('not as safe as it can be: programs can be started from shared memory (/dev/shm)', $this->health()->message);
        $wanted = self::FSTAB."# Written by server-kit (setup): no programs from shared memory.\n".Hardening::SHM."\n";
        foreach ([self::FSTAB, rtrim(self::FSTAB)] as $before) {   // also without a line end at the end
            file_put_contents("{$this->dir}/etc/fstab", $before);
            $this->assertStringNotContainsString('shared memory:', $this->setUpServer());
            $this->assertSame($wanted, $this->etc('/etc/fstab'));
            $this->assertStringContainsString('mount -o remount,bind,nosuid,nodev,noexec /dev/shm', $this->etc('/ran'));
            $this->assertStringContainsString("findmnt --verify --tab-file {$this->dir}/etc/fstab.server-kit", $this->etc('/ran'), 'checked before it is put in place');
            $this->assertFileDoesNotExist("{$this->dir}/etc/fstab.server-kit");
        }
        $this->mounted('rw,nosuid,nodev,noexec,inode64');
        unlink("{$this->dir}/ran");
        $this->setUpServer();
        $this->assertSame($wanted, $this->etc('/etc/fstab'), 'once');
        $this->assertStringNotContainsString('mount -o', $this->etc('/ran'));
        $this->assertSame(Status::Ok, $this->health()->status);
    }

    public function test_fstab_is_left_alone_when_the_line_cant_or_shouldnt_go_in(): void
    {
        $this->mounted('rw,nosuid,nodev');
        $own = self::FSTAB."tmpfs /dev/shm tmpfs defaults,size=2g 0 0\n";
        file_put_contents("{$this->dir}/etc/fstab", $own);
        $this->assertStringContainsString('/etc/fstab has a line of its own for it, so add noexec to its options there', $this->setUpServer());
        $this->assertSame($own, $this->etc('/etc/fstab'));
        $this->assertStringNotContainsString('mount -o', $this->etc('/ran'));

        file_put_contents("{$this->dir}/etc/fstab", self::FSTAB);
        $this->stub('findmnt', 'exit 1');
        $said = $this->setUpServer();
        $this->assertStringContainsString('step=! no programs from shared memory only until the next restart', $said);
        $this->assertStringContainsString('step=hardened: ', $said);
        $this->assertSame(self::FSTAB, $this->etc('/etc/fstab'));
        $this->assertFileDoesNotExist("{$this->dir}/etc/fstab.server-kit");

        $this->stub('mount', 'exit 32');
        $this->assertStringContainsString("this server doesn't let /dev/shm be changed", $this->setUpServer());
        $this->assertSame(self::FSTAB, $this->etc('/etc/fstab'));
    }

    public function test_a_virtual_server_cant_load_drivers_for_disks_one_plugs_in(): void
    {
        $this->stub('systemd-detect-virt', '[ "$*" = "-q --vm" ]');
        file_put_contents("{$this->dir}/proc/modules", "usb_storage 80000 1 uas, Live 0x0\n");
        $said = $this->setUpServer();
        $modules = $this->etc(Hardening::MODULES_FILE);
        $this->assertStringContainsString("\ninstall firewire-core /bin/false\nblacklist firewire-core\n", $modules);
        $this->assertStringContainsString("\ninstall sctp /bin/false\n", $modules);
        $this->assertStringContainsString('step=! kernel module usb-storage is in use', $said, 'the kernel writes it with _');
        $this->assertStringNotContainsString('usb-storage', $modules);

        $this->stub('modprobe', 'echo "insmod /lib/$3.ko.zst"');
        foreach (['exit 0' => true, 'exit 1' => false] as $virtual => $looked) {
            $this->stub('systemd-detect-virt', $virtual);
            $process = new Process(['bash', '-c', 'asroot() { "$@"; }; '.Hardening::read()], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
            $process->mustRun();
            $this->assertStringContainsString("module=cramfs\n", $process->getOutput());
            $this->assertSame($looked, str_contains($process->getOutput(), "module=usb-storage\n"));
        }
    }

    public function test_a_setting_only_root_can_read_is_read_as_root(): void
    {
        chmod("{$this->dir}/proc/sys/net/core/bpf_jit_harden", 0);
        $this->kernelAsRoot = 'if [ "$1" = cat ]; then chmod 600 "$2"; cat "$2"; chmod 0 "$2"; else "$@"; fi';
        $this->assertSame(Status::Ok, $this->health()->status);
        chmod("{$this->dir}/proc/sys/net/core/bpf_jit_harden", 0600);
        $this->kernel('net/core/bpf_jit_harden', 0);
        chmod("{$this->dir}/proc/sys/net/core/bpf_jit_harden", 0);
        $this->assertStringContainsString('bpf_jit_harden', $this->health()->message);
    }

    public function test_impossible_addresses_are_logged_when_all_or_every_card_does(): void
    {
        $this->kernel('net/ipv4/conf/eth0/log_martians', 0);
        $this->assertSame(Status::Ok, $this->health()->status, '"all" covers it');
        $this->kernel('net/ipv4/conf/all/log_martians', 0);
        $this->assertStringContainsString("traffic from impossible addresses isn't logged", $this->health()->message);
    }

    /** Found by the selftest: setup switches the firewall on after it hardened a new server, and that undid one setting. */
    public function test_the_firewall_doesnt_switch_the_log_for_impossible_addresses_off_again(): void
    {
        $this->assertSame(Status::Ok, $this->health()->status, 'no firewall file');
        mkdir("{$this->dir}/etc/ufw");
        $ubuntus = "# Log Martian Packets\nnet/ipv4/icmp_echo_ignore_all=0\nnet/ipv4/conf/all/log_martians=0\nnet/ipv4/conf/default/log_martians=0\n#net/ipv4/ip_forward=1\n";
        file_put_contents($this->dir.Hardening::UFW_FILE, $ubuntus);
        $this->assertSame("not as safe as it can be: traffic from impossible addresses won't be logged after a restart (log_martians in /etc/ufw/sysctl.conf)", $this->health()->message);
        $this->kernel('net/ipv4/conf/all/log_martians', 0);
        $this->kernel('net/ipv4/conf/default/log_martians', 0);
        $this->assertStringContainsString("isn't logged", $this->health()->message, 'said once');
        $this->kernel('net/ipv4/conf/all/log_martians', 1);

        $wanted = str_replace('log_martians=0', 'log_martians=1', $ubuntus);
        foreach (['the first time', 'again'] as $time) {
            $this->setUpServer();
            $this->assertSame($wanted, $this->etc(Hardening::UFW_FILE), "{$time}: only those two lines");
        }
        $this->assertSame(Status::Ok, $this->health()->status);

        file_put_contents($this->dir.Hardening::UFW_FILE, "net.ipv4.conf.all.log_martians = 0\n");
        $this->setUpServer();
        $this->assertSame("net.ipv4.conf.all.log_martians = 1\n", $this->etc(Hardening::UFW_FILE), 'with dots too');
    }

    public function test_where_traffic_comes_from_counts_for_every_card(): void
    {
        $this->kernel('net/ipv4/conf/eth0/rp_filter', 0);
        $this->assertSame(Status::Ok, $this->health()->status, '"all" covers it');
        $this->kernel('net/ipv4/conf/all/rp_filter', 0);
        $this->assertSame(Status::Warn, $this->health()->status);
        $this->kernel('net/ipv4/conf/eth0/rp_filter', 1);
        $this->assertSame(Status::Ok, $this->health()->status, 'each card has its own');

        (new Process(['rm', '-rf', "{$this->dir}/proc/sys/net/ipv6", "{$this->dir}/proc/sys/kernel/yama"]))->mustRun();
        $this->assertSame(Status::Ok, $this->health()->status, 'a kernel without IPv6 has nothing to set there');
        $this->setUpServer();
        $this->assertSame(Hardening::sysctlSettings(), $this->etc(Hardening::SYSCTL_FILE));
    }

    public function test_ssh_settings_that_are_rejected_are_taken_back_and_the_rest_goes_on(): void
    {
        $this->stub('sshd', 'echo "Bad SSH2 mac spec" >&2; exit 255');
        $said = $this->setUpServer();
        $this->assertStringContainsString('step=! SSH hardening left out, sshd rejected it: Bad SSH2 mac spec', $said);
        $this->assertStringNotContainsString('ssh_changed', $said);
        $this->assertFileDoesNotExist($this->dir.Hardening::SSH_FILE);
        $this->assertStringNotContainsString('reload ssh', $this->etc('/ran'));
        $this->assertNotSame('', $this->etc(Hardening::SYSCTL_FILE));
    }

    /** A server that changes its SSH settings and then lets no new connection in: the open one takes them back. */
    public function test_setup_takes_the_ssh_settings_back_when_a_new_login_fails(): void
    {
        config(['server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'source' => 'git@github.com:you/shop.git']]]);
        foreach (['works' => 0, 'fails' => 255] as $login => $code) {
            $sent = "{$this->dir}/sent-{$login}";
            $this->stub('ssh', <<<SH
            in=\$(cat); echo "\$* :: \$in" >> {$sent}
            case "\$in" in
              *'echo login=ok'*) exit {$code};;
              *'step=hardened'*) echo ssh_changed=yes;;
              *'pretty='*) printf 'os=ubuntu\nversion=26.04\npretty=Ubuntu 26.04\nuser=admin\nuid=1000\nmodel=\narch=amd64\nsudo=nopasswd\n';;
            esac
            SH);
            $this->app->bind(Ssh::class, fn () => new Ssh([], "{$this->dir}/bin/ssh"));
            Artisan::call('server:setup', ['server-name' => 'web', '--only' => 'base', '--no-upgrade' => true, '--no-reboot' => true, '--yes' => true]);
            $said = Artisan::output();
            $log = (string) file_get_contents($sent);
            $this->assertStringContainsString('echo login=ok', $log, $said);
            $this->assertMatchesRegularExpression('/ControlPath=none[^\n]*:: [^:]*echo login=ok/', $log, 'over a connection of its own');
            $undone = 'rm -f '.Hardening::SSH_FILE."\nasroot systemctl reload ssh";
            $login === 'works'
                ? $this->assertStringNotContainsString($undone, $log)
                : $this->assertStringContainsString($undone, $log);
            $this->assertSame($login === 'fails', str_contains($said, 'so they were taken back'), $said);
        }
    }

    public function test_the_scripts_are_valid_bash(): void
    {
        foreach ([Hardening::apply(), Hardening::read(), Hardening::undoSsh()] as $script) {
            $process = new Process(['bash', '-n'], input: $script);
            $process->run();
            $this->assertSame('', $process->getErrorOutput());
        }
    }

    public function test_health_names_what_is_missing(): void
    {
        $result = $this->check(self::GOOD);
        $this->assertSame(Status::Ok, $result->status, $result->message);

        foreach ([
            ['x11forwarding=no', 'x11forwarding=yes', 'SSH', 'graphical forwarding'],
            ['logingracetime=60', 'logingracetime=120', 'SSH', '120 seconds'],
            ['logingracetime=60', 'logingracetime=0', 'SSH', 'forever'],
            ['hmac-sha2-256', 'hmac-sha1', 'SSH', 'SHA-1'],
            ['allowagentforwarding=no', 'allowagentforwarding=yes', 'SSH', 'agent forwarding'],
            ['clientaliveinterval=60', 'clientaliveinterval=0', 'SSH', 'dead connections stay open'],
            ['clientalivecountmax=2', 'clientalivecountmax=0', 'SSH', 'dead connections stay open'],
            ['suid_dumpable=0', "suid_dumpable=0\nsshd_config=open", 'SSH', 'others can read /etc/ssh/sshd_config'],
            ['send_redirects=0', 'send_redirects=1', 'network', 'like a router'],
            ['core=|/bin/false', 'core=|/usr/share/apport/apport -p%p', 'crash dumps', 'in memory'],
            ['suid_dumpable=0', 'suid_dumpable=2', 'crash dumps', 'run as root'],
            ['suid_dumpable=0', "suid_dumpable=0\nmodule=cramfs\nmodule=rds", 'kernel modules', 'cramfs, rds'],
            ['suid_dumpable=0', "suid_dumpable=0\ncron=/etc/crontab", 'cron files', '/etc/crontab'],
            ['suid_dumpable=0', "suid_dumpable=0\nshm=rw,nosuid,nodev,inode64", 'shared memory', 'programs can be started from shared memory (/dev/shm)'],
        ] as [$good, $bad, $group, $why]) {
            $result = $this->check(str_replace($good, $bad, self::GOOD));
            $this->assertSame(Status::Warn, $result->status, $bad);
            $this->assertStringStartsWith('not as safe as it can be: ', $result->message);
            $this->assertStringContainsString($why, $result->message, 'one problem is named');
            $this->assertStringStartsWith("{$group}: ", $result->details[0]);
        }
        $this->assertSame('Run: composer server setup --server=web --only=base --no-upgrade', (new HardeningCheck)->advice($this->server()));
        $this->assertSame(Status::Skip, $this->check('sudo: a password is required')->status);
        $this->assertSame('could not read the settings', $this->check('')->message);
    }

    /** cramfs needs mtd: modprobe would load that, and then be stopped. */
    public function test_a_blocked_module_that_needs_another_one_is_not_open(): void
    {
        $this->stub('modprobe', 'case "$3" in cramfs) echo "insmod /lib/mtd.ko.zst"; echo "install /bin/false ";; hfs) echo "install /bin/false ";; rds) echo "insmod /lib/rds.ko.zst";; *) echo "FATAL: not found" >&2; exit 1;; esac');
        $process = new Process(['bash', '-c', 'asroot() { "$@"; }; '.Hardening::read()], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $process->mustRun();
        preg_match_all('/^module=(.*)$/m', $process->getOutput(), $m);
        $this->assertSame(['rds'], $m[1]);
    }

    /** Cron's files are for root only now: the scheduler check must read them as root. */
    public function test_the_scheduler_check_reads_cron_as_root(): void
    {
        $this->assertStringContainsString("asroot sh -c 'cat /etc/crontab /etc/cron.d/*", (string) (new Scheduler)->command($this->server()));
    }
}
