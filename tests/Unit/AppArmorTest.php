<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\AppArmor;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class AppArmorTest extends TestCase
{
    /** As Ubuntu 26.04 says it (shortened). */
    private const PROFILES = ['/usr/sbin/chronyd' => 'enforce', 'rsyslogd' => 'enforce', 'Xorg' => 'complain', 'crun' => 'unconfined'];

    private const RUNNING = [
        '/usr/sbin/chronyd' => [['profile' => '/usr/sbin/chronyd', 'pid' => '10', 'status' => 'enforce'], ['profile' => '/usr/sbin/chronyd', 'pid' => '11', 'status' => 'enforce']],
        '/usr/sbin/rsyslogd' => [['profile' => 'rsyslogd', 'pid' => '12', 'status' => 'enforce']],
    ];

    /** @param  array<string, mixed>  $running */
    private function check(array $running = self::RUNNING, string $more = '', string $service = 'active', array $profiles = self::PROFILES): Result
    {
        return $this->says("enabled=Y\ninstalled=yes\nservice={$service}\nunit=12 rsyslog.service\n{$more}status=".json_encode(['version' => '2', 'profiles' => $profiles, 'processes' => $running], JSON_UNESCAPED_SLASHES));
    }

    private function says(string $output): Result
    {
        return (new AppArmor)->evaluate($this->server(), new Output($output));
    }

    public function test_on_with_the_programs_it_protects(): void
    {
        $result = $this->check();
        $this->assertSame([Status::Ok, 'on, protects 2 running programs: chronyd, rsyslogd'], [$result->status, $result->message]);
        $this->assertStringContainsString("don't run: Xorg", implode("\n", $result->details));

        $this->assertSame('on; no running program has rules', $this->check([])->message);
        $this->assertSame(Status::Ok, $this->check(['/usr/bin/crun' => [['profile' => 'crun', 'pid' => '9', 'status' => 'unconfined']]])->status, 'rules that limit nothing');
        $this->assertSame('on, protects 1 running program: chronyd', $this->check(['/usr/sbin/chronyd' => ['profile' => '/usr/sbin/chronyd', 'pid' => '10', 'status' => 'enforce']])->message, 'an older aa-status');
    }

    public function test_off(): void
    {
        foreach ([
            ["enabled=N\ncmdline=yes\nservice=inactive\nstatus=", Status::Fail, 'switched off in the settings', 'update-grub'],
            ["enabled=\nservice=inactive\nstatus=", Status::Fail, 'the kernel runs without it', 'journalctl'],
            ["enabled=Y\nservice=inactive\nstatus=", Status::Fail, 'the package apparmor is missing', 'apt-get install -y apparmor'],
            ["pi=yes\nenabled=\nservice=inactive\nstatus=", Status::Skip, 'Raspberry Pi OS', ''],
            ['container=yes', Status::Skip, 'a container', ''],
            ["enabled=Y\ninstalled=yes\nservice=active\nstatus=sudo: a password is required", Status::Skip, 'no admin login', ''],
            ["enabled=Y\ninstalled=yes\nservice=active\nstatus=oops", Status::Warn, 'could not read the rules', ''],
            ['', Status::Warn, 'could not read', ''],
        ] as [$output, $status, $why, $fix]) {
            $result = $this->says($output);
            $this->assertSame($status, $result->status, $output);
            $this->assertStringContainsString($why, $result->message);
            $this->assertStringContainsString($fix, (string) $result->hint);
        }
        $this->assertSame(Status::Fail, $this->check(service: 'inactive')->status);
        $this->assertSame('no rules are in force', $this->check([], profiles: ['Xorg' => 'complain'])->message);
    }

    public function test_a_running_program_that_does_not_follow_its_rules(): void
    {
        $rsyslog = fn (string $mode, string $pid = '12') => ['/usr/sbin/rsyslogd' => [['profile' => 'rsyslogd', 'pid' => $pid, 'status' => $mode]]];
        foreach ([
            [$this->check($rsyslog('unconfined')), 'rsyslogd runs outside its rules', 'sudo systemctl restart rsyslog.service'],
            [$this->check($rsyslog('unconfined', '99')), 'rsyslogd runs outside its rules', 'sudo reboot'],
            [$this->check($rsyslog('complain')), 'rsyslogd may do anything: its rules only report', 'sudo aa-enforce /usr/sbin/rsyslogd'],
            [$this->check(more: "disabled=usr.sbin.chronyd chrony.service\n"), 'chronyd may do anything: its rules are switched off', 'sudo rm /etc/apparmor.d/disable/usr.sbin.chronyd && sudo systemctl reload apparmor && sudo systemctl restart chrony.service'],
        ] as [$result, $why, $fix]) {
            $this->assertSame(Status::Warn, $result->status);
            $this->assertStringContainsString($why, $result->message);
            $this->assertStringContainsString($fix, (string) $result->hint);
        }
    }

    public function test_what_is_read(): void
    {
        $dir = sys_get_temp_dir().'/sk-apparmor-'.bin2hex(random_bytes(4));
        mkdir("{$dir}/bin", 0755, true);
        mkdir("{$dir}/disable");
        foreach (['usr.sbin.chronyd', 'usr.sbin.rsyslogd', 'usr.bin.firefox'] as $name) {
            symlink("/etc/apparmor.d/{$name}", "{$dir}/disable/{$name}");
        }
        foreach ([
            'systemd-detect-virt' => 'exit 1',
            'systemctl' => 'echo active',
            'pgrep' => 'case "$*" in *firefox) exit 1;; *) echo 10;; esac',
            'ps' => 'case "$*" in *-p*) echo chrony.service;; *) printf "10 chrony.service\n11 session-1.scope\n";; esac',
            'aa-status' => "printf '{\\n\"version\": \"2\"}\\n'",
        ] as $name => $script) {
            file_put_contents("{$dir}/bin/{$name}", "#!/bin/bash\n{$script}\n");
            chmod("{$dir}/bin/{$name}", 0755);
        }
        file_put_contents("{$dir}/enabled", "Y\n");
        $read = function (string $release, string $cmdline) use ($dir): array {
            file_put_contents("{$dir}/os-release", $release);
            file_put_contents("{$dir}/cmdline", $cmdline);
            $script = str_replace(
                ['/sys/module/apparmor/parameters/enabled', '/etc/apparmor.d/disable/', '/etc/os-release', '/proc/cmdline', '/proc/device-tree/model'],
                ["{$dir}/enabled", "{$dir}/disable/", "{$dir}/os-release", "{$dir}/cmdline", "{$dir}/no-model"],
                (string) (new AppArmor)->command($this->server()),
            );
            $process = new Process(['bash', '-c', "PATH={$dir}/bin:\$PATH; asroot() { \"\$@\"; }\n{$script}"]);
            $process->mustRun();

            return explode("\n", trim($process->getOutput()));
        };
        $new = $read("ID=ubuntu\nVERSION_ID=\"26.04\"\n", 'root=LABEL=x ro');
        $old = $read("ID=ubuntu\nVERSION_ID=\"22.04\"\n", 'root=LABEL=x apparmor=0 ro');
        (new Process(['rm', '-rf', $dir]))->run();

        $this->assertSame(['enabled=Y', 'installed=yes', 'service=active', 'disabled=usr.sbin.chronyd chrony.service', 'disabled=usr.sbin.rsyslogd chrony.service', 'unit=10 chrony.service', 'status={"version": "2"}'], $new);
        $this->assertContains('cmdline=yes', $old);
        $this->assertNotContains('disabled=usr.sbin.rsyslogd chrony.service', $old, 'Ubuntu 22.04 comes with it off');
    }
}
