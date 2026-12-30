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
    private const GOOD = "x11forwarding=no\nlogingracetime=60\nmacs=umac-128-etm@openssh.com,hmac-sha2-256\nsend_redirects=0\nsecure_redirects=0\ncore=|/bin/false\nsuid_dumpable=0\n";

    private string $dir;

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
        $this->stub('sudo', 'shift; exec "$@"');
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

    private function kernel(string $path, int $value): void
    {
        @mkdir(dirname("{$this->dir}/proc/sys/{$path}"), 0755, true);
        file_put_contents("{$this->dir}/proc/sys/{$path}", "{$value}\n");
    }

    /** What health says after reading the pretended server. */
    private function health(): Result
    {
        $script = str_replace('/proc/sys/$1', "{$this->dir}/proc/sys/\$1", 'asroot() { "$@"; }; '.Hardening::read());
        $process = new Process(['bash', '-c', $script], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $process->mustRun();
        preg_match_all('~^(?:kernel|fs|net)/.*$~m', $process->getOutput(), $m);
        $this->assertCount(count(Hardening::KERNEL), $m[0]);

        return $this->check(self::GOOD.implode("\n", $m[0]));
    }

    private function setUpServer(): string
    {
        $script = str_replace([' /etc/', '"/etc/', '/proc/modules', '/proc/sys/$1', '/usr/lib/systemd/systemd-sysctl'], [" {$this->dir}/etc/", "\"{$this->dir}/etc/", "{$this->dir}/proc/modules", "{$this->dir}/proc/sys/\$1", 'sysctl systemd'], Hardening::apply());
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
            ['send_redirects=0', 'send_redirects=1', 'network', 'like a router'],
            ['core=|/bin/false', 'core=|/usr/share/apport/apport -p%p', 'crash dumps', 'in memory'],
            ['suid_dumpable=0', 'suid_dumpable=2', 'crash dumps', 'run as root'],
            ['suid_dumpable=0', "suid_dumpable=0\nmodule=cramfs\nmodule=rds", 'kernel modules', 'cramfs, rds'],
            ['suid_dumpable=0', "suid_dumpable=0\ncron=/etc/crontab", 'cron files', '/etc/crontab'],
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
