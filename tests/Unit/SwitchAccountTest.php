<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** `user --disable` and `--enable`, on a pretended server: its /etc and its programs are files of the test. */
class SwitchAccountTest extends TestCase
{
    private const UBUNTU = 'ubuntu:x:1000:1000:Ubuntu:%s/home/ubuntu:/bin/bash';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-account-'.bin2hex(random_bytes(4));
        foreach (['bin', 'etc/cron.d', 'state', 'app', 'home/ubuntu/.ssh', 'home/deploy'] as $folder) {
            mkdir("{$this->dir}/{$folder}", 0755, true);
        }
        file_put_contents("{$this->dir}/home/ubuntu/.ssh/authorized_keys", "ssh-ed25519 AAAA you@laptop\n");
        file_put_contents("{$this->dir}/etc/passwd", "root:x:0:0:root:/root:/bin/bash\npostgres:x:110:110::/var/lib/postgresql:/bin/bash\n".sprintf(self::UBUNTU, $this->dir)
            ."\nadmin:x:1001:1001::/home/admin:/bin/bash\ndeploy:x:1002:1002::/home/deploy:/bin/bash\nanna:x:1003:1003::/home/anna:/bin/bash\nowner:x:1004:1004::/home/owner:/bin/bash\n");
        file_put_contents("{$this->dir}/etc/shadow", "root:*:1::::::\npostgres:!:1::::::\nubuntu:!:1:0:99999:7:::\nadmin:*:1:0:99999:7:::\ndeploy:*:1:0:99999:7:::\nanna:*:1:0:99999:7:::\nowner:*:1:0:99999:7:::\n");
        file_put_contents("{$this->dir}/etc/crontab", "# m h dom mon dow user command\n17 * * * * root run-parts\n");

        $this->stub('id', 'case "$1" in -un) echo admin;; -u) echo 1001;; -nG) [ "$2" = ubuntu ] && echo "ubuntu sudo" || echo "$2";; esac');
        // sudo -n COMMAND; "sudo -n true" is the test of the way in, which a test can make fail.
        $this->stub('sudo', "shift\nif [ \"\$1\" = true ]; then n=\$(cat {$this->dir}/logins 2>/dev/null || echo 0); echo \$((n + 1)) > {$this->dir}/logins; [ ! -f {$this->dir}/broken ] || [ \"\$n\" -lt \"\$(cat {$this->dir}/broken)\" ]; exit; fi\n[ \"\$1\" = sudo ] && exit 0\nexec \"\$@\"");
        $this->stub('journalctl', "case \"\$*\" in *Accepted*) cat {$this->dir}/last 2>/dev/null;; *) echo '1794139200.1 web kernel: first';; esac");
        $this->stub('ps', "cat {$this->dir}/runs 2>/dev/null");
        $this->stub('crontab', "cat {$this->dir}/cron 2>/dev/null");
        $this->stub('stat', 'case "$2" in %U) echo owner;; %W) echo 1796558400;; esac');
        $this->stub('usermod', <<<SH
        echo "\$@" >> {$this->dir}/usermod
        [ ! -f {$this->dir}/stuck ] || exit 0
        awk -F: -v OFS=: -v u="\$5" -v s="\$4" '\$1 == u {\$7 = s} {print}' {$this->dir}/etc/passwd > {$this->dir}/p && mv {$this->dir}/p {$this->dir}/etc/passwd
        awk -F: -v OFS=: -v u="\$5" -v e="\$2" '\$1 == u {\$8 = e} {print}' {$this->dir}/etc/shadow > {$this->dir}/s && mv {$this->dir}/s {$this->dir}/etc/shadow
        SH);
        file_put_contents("{$this->dir}/ssh", "#!/bin/bash\ncase \" \$* \" in *' -O '*) exit 0;; esac\nexport PATH={$this->dir}/bin:\$PATH\nf=\$(mktemp {$this->dir}/script.XXXX)\n"
            ."sed 's#/var/lib/server-kit#{$this->dir}/state#g; s#/etc/#{$this->dir}/etc/#g' > \$f\nbash \$f\n");
        chmod("{$this->dir}/ssh", 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], "{$this->dir}/ssh"));
        config(['server-kit.security.logins' => ['anna'], 'server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'url' => 'https://example.com', 'source' => 'git@github.com:you/shop.git', 'path' => "{$this->dir}/app"]]]);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function stub(string $name, string $script): void
    {
        file_put_contents("{$this->dir}/bin/{$name}", "#!/bin/bash\n{$script}\n");
        chmod("{$this->dir}/bin/{$name}", 0755);
    }

    /** @param  array<string, mixed>  $options */
    private function says(array $options, int $exit): string
    {
        $code = Artisan::call('server:user', ['--server' => 'web', '--no-interaction' => true] + $options);
        $output = trim((string) preg_replace('/\s+/', ' ', Artisan::output()));
        $this->assertSame($exit, $code, $output);

        return $output;
    }

    private function line(string $file, string $user): string
    {
        return (string) current(preg_grep("/^{$user}:/", file("{$this->dir}/etc/{$file}", FILE_IGNORE_NEW_LINES) ?: []));
    }

    private function changed(): bool
    {
        return is_file("{$this->dir}/usermod");
    }

    public function test_it_turns_a_login_off_and_on_again_as_it_was(): void
    {
        [$passwd, $shadow] = [$this->line('passwd', 'ubuntu'), $this->line('shadow', 'ubuntu')];

        $said = $this->says(['--disable' => 'ubuntu', '--yes' => true], 0);
        $this->assertStringContainsString('ubuntu on web can log in with 1 SSH key and become root.', $said);
        $this->assertStringContainsString('Made on Dec 6, 2026.', $said);
        $this->assertStringContainsString("No SSH login in the server's log, which starts on Nov 8, 2026.", $said);
        $this->assertStringContainsString('It runs no programs now.', $said);
        $this->assertStringContainsString('✓ admin can log in and become root without it', $said);
        $this->assertStringContainsString('✓ ubuntu is off', $said);
        $this->assertStringContainsString('✓ admin can still log in and become root', $said);
        $this->assertStringEndsWith(':/usr/sbin/nologin', $this->line('passwd', 'ubuntu'));
        $this->assertSame('ubuntu:!:1:0:99999:7::1:', $this->line('shadow', 'ubuntu'));
        $this->assertFileExists("{$this->dir}/home/ubuntu/.ssh/authorized_keys", 'nothing is deleted');

        $this->assertStringContainsString('ubuntu is already off', $this->says(['--disable' => 'ubuntu', '--yes' => true], 0));
        $this->assertStringContainsString('ubuntu is on again', $this->says(['--enable' => 'ubuntu', '--yes' => true], 0));
        $this->assertSame([$passwd, $shadow], [$this->line('passwd', 'ubuntu'), $this->line('shadow', 'ubuntu')]);
        $this->assertStringContainsString('ubuntu is already on', $this->says(['--enable' => 'ubuntu', '--yes' => true], 0));
    }

    public function test_an_end_date_and_another_shell_come_back(): void
    {
        $file = "{$this->dir}/etc/shadow";
        file_put_contents($file, str_replace('ubuntu:!:1:0:99999:7:::', 'ubuntu:!:1:0:99999:7::99999:', (string) file_get_contents($file)));
        $file = "{$this->dir}/etc/passwd";
        file_put_contents($file, str_replace('ubuntu:/bin/bash', 'ubuntu:/bin/zsh', (string) file_get_contents($file)));
        $this->says(['--disable' => 'ubuntu', '--yes' => true], 0);
        $this->says(['--enable' => 'ubuntu', '--yes' => true], 0);
        $this->assertStringEndsWith(':/bin/zsh', $this->line('passwd', 'ubuntu'));
        $this->assertSame('ubuntu:!:1:0:99999:7::99999:', $this->line('shadow', 'ubuntu'));
    }

    public function test_it_says_what_would_notice(): void
    {
        file_put_contents("{$this->dir}/runs", "node\nbash\nnode\n");
        file_put_contents("{$this->dir}/cron", "# mine\nMAILTO=me\n0 3 * * * /home/ubuntu/copy.sh\n");
        file_put_contents("{$this->dir}/etc/cron.d/x", "@daily ubuntu /bin/true\n0 1 * * * root /bin/true\n");
        file_put_contents("{$this->dir}/last", "1798200000.5 web sshd-session[1]: Accepted publickey for ubuntu from 203.0.113.7\n");
        $said = $this->says(['--disable' => 'ubuntu'], 1);
        $this->assertStringContainsString('It runs now: bash, node.', $said);
        $this->assertStringContainsString('It has 2 cron jobs, which will stop.', $said);
        $this->assertStringContainsString('Last SSH login: Dec 25, 2026.', $said);
        $this->assertStringContainsString('Nothing was changed: this needs your yes.', $said, '-n is not a yes');
        $this->assertFalse($this->changed());
    }

    public function test_it_asks_and_enter_means_no(): void
    {
        $this->artisan('server:user', ['--server' => 'web', '--disable' => 'ubuntu'])
            ->expectsConfirmation('Turn off ubuntu?', 'no')->expectsOutputToContain('Nothing was changed.')->assertExitCode(1);
        $this->assertFalse($this->changed());
        $this->artisan('server:user', ['--server' => 'web', '--disable' => 'ubuntu'])->expectsConfirmation('Turn off ubuntu?', 'yes')->assertExitCode(0);
        $this->assertTrue($this->changed());
    }

    public function test_it_refuses_accounts_that_are_needed(): void
    {
        foreach ([
            'root' => 'root stays',
            'admin' => 'server-kit logs in as admin',
            'deploy' => 'Your app on web runs as deploy',
            'owner' => 'its files belong to owner',
            'postgres' => 'belongs to the system or a program (user number 110)',
            'anna' => 'is in security.logins',
            'nobody-here' => 'There is no user nobody-here on web',
        ] as $name => $why) {
            $said = $this->says(['--disable' => $name, '--yes' => true], 1);
            $this->assertStringContainsString($why, $said);
            $this->assertStringContainsString('Nothing was changed.', $said);
        }
        $this->assertFalse($this->changed());
    }

    public function test_your_own_way_in_comes_first(): void
    {
        file_put_contents("{$this->dir}/broken", '0');
        $this->assertStringContainsString("A new login as admin didn't work", $this->says(['--disable' => 'ubuntu', '--yes' => true], 1));
        $this->assertFalse($this->changed());

        // It works before the change, and not after it.
        file_put_contents("{$this->dir}/broken", '2');
        $this->assertStringContainsString('Turning ubuntu on again', $this->says(['--disable' => 'ubuntu', '--yes' => true], 1));
        $this->assertStringEndsWith(':/bin/bash', $this->line('passwd', 'ubuntu'));
    }

    public function test_a_change_that_does_not_hold_is_said(): void
    {
        touch("{$this->dir}/stuck");
        $this->assertStringContainsString("ubuntu can still log in: the change didn't hold", $this->says(['--disable' => 'ubuntu', '--yes' => true], 1));
    }

    public function test_a_mistake_in_the_options_never_sets_up_the_admin_user(): void
    {
        foreach ([
            [['--disable' => null], '--disable needs the name of an account'],
            [['--disable' => ''], '--disable needs the name of an account'],
            [['--enable' => ''], '--enable needs the name of an account'],
            [['--disable' => 'ubuntu', '--enable' => 'anna'], "don't go together"],
            [['--disable' => 'ubuntu', '--name' => 'admin'], "--disable doesn't go together with --name"],
        ] as [$options, $why]) {
            $this->assertStringContainsString($why, $this->says($options + ['--yes' => true], 1));
        }
        $this->artisan('server:user', ['--server' => 'web', '--disable' => 'x; reboot', '--yes' => true])->expectsOutputToContain('is not a user name')->assertExitCode(1);
        $this->assertFalse($this->changed());
        $this->assertSame([], glob("{$this->dir}/script.*"), 'nothing was sent to the server');
    }
}
