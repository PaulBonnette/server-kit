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
        mkdir("{$this->dir}/proc");
        file_put_contents("{$this->dir}/etc/ssh/sshd_config", "Include /etc/ssh/sshd_config.d/*.conf\n");
        file_put_contents("{$this->dir}/etc/crontab", "# x\n");
        chmod("{$this->dir}/etc/crontab", 0644);
        file_put_contents("{$this->dir}/proc/modules", "sctp 400000 4 - Live 0x0\nhfs 60000 0 - Live 0x0\n");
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

    private function setUpServer(): string
    {
        $script = str_replace([' /etc/', '"/etc/', '/proc/modules', '/usr/lib/systemd/systemd-sysctl'], [" {$this->dir}/etc/", "\"{$this->dir}/etc/", "{$this->dir}/proc/modules", 'sysctl systemd'], Hardening::apply());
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
            $this->assertSame("not as safe as it can be: {$group}", $result->message);
            $this->assertStringContainsString($why, implode("\n", $result->details));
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
