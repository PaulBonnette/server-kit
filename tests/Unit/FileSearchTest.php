<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Checks\Permissions;
use PaulBonnette\ServerKit\Health\Checks\RootPrograms;
use PaulBonnette\ServerKit\Health\FileSearch;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\RemoteScript;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** root-programs and permissions, and the search they share. */
class FileSearchTest extends TestCase
{
    private const SUM = '9a31590ae87403e43046785e069a7ed4';

    private const FINE = "read=yes\nfile=settings 644 root root /etc/passwd\nfile=secret 640 root shadow /etc/shadow\nfile=key 600 root root /etc/ssh/ssh_host_rsa_key\n"
        ."file=login:admin 750 admin admin /home/admin\ncount-open=0\ncount-nobody=0\nextra=4755 root root /usr/bin/sudo\nextra=2755 root shadow /usr/bin/chage\n"
        .'is='.self::SUM."  /usr/bin/sudo\nis=".self::SUM."  /usr/bin/chage\npackage=".self::SUM." sudo /usr/bin/sudo\npackage=- passwd /usr/bin/chage\n";

    /** @param  list<string>  $mine */
    private function check(string $more = '', array $mine = [], Check $check = new RootPrograms): Result
    {
        return $check->evaluate($this->server([], ['security.root_programs' => $mine]), new Output(self::FINE.$more));
    }

    public function test_all_is_well(): void
    {
        foreach ([[new RootPrograms, '2, all from packages'], [new Permissions, 'private files are private, no files open to everyone']] as [$check, $fine]) {
            $result = $this->check(check: $check);
            $this->assertSame([Status::Ok, $fine], [$result->status, $result->message]);
            $this->assertSame(Status::Skip, $check->evaluate($this->server(), new Output('sudo: a password is required'))->status);
            $this->assertSame(Status::Warn, $check->evaluate($this->server(), new Output("read=yes\n"))->status, 'nothing read is not the same as nothing wrong');

            $slow = $this->check("slow=yes\n", check: $check);
            $this->assertSame(Status::Warn, $slow->status, 'half a search is not all is well');
            $this->assertSame('not every file was looked at in 60 s: just after a restart the disk is slow', $slow->message);
            $none = $check->evaluate($this->server(), new Output("read=yes\nfile=settings 644 root root /etc/passwd\nslow=yes\ncount-open=0\ncount-nobody=0\n"));
            $this->assertSame([Status::Warn, $slow->message], [$none->status, $none->message], 'out of time before it found anything');
            $this->assertStringContainsString('--check=permissions,root-programs', (string) $none->hint);
        }
    }

    public function test_each_says_only_its_own_problems(): void
    {
        $this->assertSame(Status::Ok, $this->check("extra=4755 root root /usr/local/bin/x\n", check: new Permissions)->status);
        $this->assertSame(Status::Ok, $this->check("file=secret 644 root shadow /etc/shadow\n")->status);
    }

    public function test_the_search_runs_once_for_both(): void
    {
        $commands = ['other' => 'echo x'];
        foreach ([new Permissions, new RootPrograms] as $check) {
            $commands[$check->name()] = (string) $check->command($this->server());
        }
        $this->assertSame(1, substr_count(RemoteScript::build($commands, ['root-programs']), 'findmnt'));
        $outputs = RemoteScript::parse(RemoteScript::MARK." BEGIN permissions,root-programs\nread=yes\n".RemoteScript::MARK." END permissions,root-programs 0\n")['outputs'];
        $this->assertSame(['permissions', 'root-programs'], array_keys($outputs));
    }

    public function test_programs_with_extra_rights(): void
    {
        $sum = self::SUM;
        foreach ([
            ["extra=4755 root root /usr/local/bin/x\nis={$sum}  /usr/local/bin/x\n", '/usr/local/bin/x runs as root for everyone and is from no package', 'sudo chmod ug-s /usr/local/bin/x'],
            ["extra=4755 root root /usr/bin/bash\nis={$sum}  /usr/bin/bash\npackage={$sum} bash /usr/bin/bash\n", '/usr/bin/bash runs as root for everyone, which its package is not known to ask for', 'sudo chmod ug-s /usr/bin/bash'],
            ["extra=4755 root root /usr/bin/su\nis=".strrev($sum)."  /usr/bin/su\npackage={$sum} util-linux /usr/bin/su\n", 'is not what the package util-linux installed', 'apt-get install --reinstall -y util-linux'],
            ["extra=2755 root shadow /tmp/y\n", '/tmp/y runs with the rights of the group shadow for everyone', 'sudo chmod ug-s /tmp/y'],
            ["extra=4755 root root /home/x/a b;reboot\n", 'a b;reboot runs as root', "sudo chmod ug-s '/home/x/a b;reboot'"],
        ] as [$more, $why, $fix]) {
            $result = $this->check($more);
            $this->assertSame(Status::Fail, $result->status, $more);
            $this->assertStringContainsString($why, $result->message);
            $this->assertStringContainsString($fix, (string) $result->hint);
        }
        $this->assertSame('2 from packages, 1 of your own', $this->check("extra=4755 root root /usr/local/bin/x\n", ['/usr/local/bin/x'])->message, 'security.root_programs');
        $this->assertSame(Status::Fail, $this->check("extra=4755 root root /usr/local/bin/x2\n", ['/usr/local/bin/x'])->status);
    }

    public function test_who_can_read_and_change(): void
    {
        foreach ([
            ['settings 666 root root /etc/passwd', 'others can change who may log in', 'chmod go-w /etc/passwd'],
            ['settings 440 anna root /etc/sudoers.d/x', 'others can change', 'chown root /etc/sudoers.d/x'],
            ['settings 664 root staff /etc/group', 'others can change', 'chmod go-w'],
            ['secret 644 root shadow /etc/shadow', 'others can read password hashes', 'chmod 640 /etc/shadow'],
            ['secret 640 root users /etc/shadow', 'others can read password hashes', 'chown root:shadow /etc/shadow'],
            ['key 644 root root /etc/ssh/ssh_host_rsa_key', "others can read the server's SSH key", 'chmod 600'],
            ['login:admin 664 admin www-data /home/admin/.ssh/authorized_keys', 'others can change the keys that log in as admin', 'chown admin /home/admin/.ssh/authorized_keys'],
        ] as [$file, $why, $fix]) {
            $result = $this->check("file={$file}\n", check: new Permissions);
            $this->assertSame(Status::Fail, $result->status, $file);
            $this->assertStringContainsString($why, $result->message);
            $this->assertStringContainsString($fix, (string) $result->hint);
        }
        foreach (['settings 664 root root /etc/group', 'login:admin 664 admin admin /home/admin/.ssh', 'login:admin 600 root root /home/admin/.ssh/authorized_keys', 'secret 600 root root /etc/shadow'] as $file) {
            $this->assertSame(Status::Ok, $this->check("file={$file}\n", check: new Permissions)->status, $file);
        }
    }

    public function test_files_of_everyone_and_of_nobody(): void
    {
        $fine = fn (string $kind) => str_replace("count-{$kind}=0\n", '', self::FINE);
        $says = fn (string $output) => (new Permissions)->evaluate($this->server(), new Output($output));

        $one = $says($fine('open')."count-open=1\nopen=/var/www/x\n");
        $this->assertSame([Status::Warn, '/var/www/x: everyone on the server may change it'], [$one->status, $one->message]);
        $this->assertStringContainsString('sudo chmod o-w /var/www/x', (string) $one->hint);

        $many = $says($fine('nobody')."count-nobody=30\nnobody=/srv/a\nnobody=/srv/b\n");
        $this->assertSame([Status::Warn, '/srv/a and 29 more: no user on the server owns them'], [$many->status, $many->message]);
        $this->assertStringContainsString('chown root:root /srv/a /srv/b', (string) $many->hint);
    }

    public function test_what_was_found_stays_when_time_runs_out(): void
    {
        $dir = sys_get_temp_dir().'/sk-slow-'.bin2hex(random_bytes(4));
        mkdir("{$dir}/bin", 0755, true);
        // A search that finds one file and then waits for the disk.
        file_put_contents("{$dir}/bin/find", "#!/bin/bash\necho 'open=/srv/x'\nexec sleep 20\n");
        chmod("{$dir}/bin/find", 0755);
        $script = str_replace('patience=60', 'patience=1', FileSearch::command(), $replaced);
        $this->assertSame(1, $replaced);
        $process = new Process(['bash', '-s'], null, ['PATH' => "{$dir}/bin:".getenv('PATH')], "asroot() { \"\$@\"; }\n{$script}");
        $process->run();
        (new Process(['rm', '-rf', $dir]))->run();
        $said = explode("\n", $process->getOutput());
        $this->assertContains('slow=yes', $said);
        $this->assertContains('open=/srv/x', $said);
    }

    /** The search itself, in a folder of the test. */
    public function test_what_is_found(): void
    {
        $dir = sys_get_temp_dir().'/sk-files-'.bin2hex(random_bytes(4));
        foreach (['bin', 'etc/ssh', 'etc/sudoers.d', 'info', 'disk/usr/bin', 'disk/open', 'disk/shared', 'home/admin/.ssh'] as $folder) {
            mkdir("{$dir}/{$folder}", 0755, true);
        }
        foreach (['disk/usr/bin/su' => 04755, 'disk/usr/bin/sudo.x' => 04755, 'disk/usr/bin/odd' => 02755, 'disk/usr/bin/plain' => 0755, 'disk/all' => 0666, 'home/admin/.ssh/authorized_keys' => 0600, 'etc/shadow' => 0640] as $file => $mode) {
            file_put_contents("{$dir}/{$file}", $file);
            chmod("{$dir}/{$file}", $mode);
        }
        chmod("{$dir}/disk/open", 0777);
        chmod("{$dir}/disk/shared", 01777);
        file_put_contents("{$dir}/etc/passwd", "root:x:0:0:root:/none:/bin/bash\nadmin:x:1001:1001::{$dir}/home/admin:/bin/bash\n");
        $path = ltrim("{$dir}/disk/usr/bin/su", '/');
        file_put_contents("{$dir}/info/util-linux:amd64.md5sums", md5('disk/usr/bin/su')."  {$path}\n".md5('x')."  usr/bin/other\n");
        file_put_contents("{$dir}/bin/dpkg", "#!/bin/bash\ncase \"\$2\" in *odd) echo \"oddities:amd64: \$2\";; *) exit 1;; esac\n");
        chmod("{$dir}/bin/dpkg", 0755);

        $script = str_replace(['/etc/', '/var/lib/dpkg/info/'], ["{$dir}/etc/", "{$dir}/info/"], FileSearch::command());
        $script = (string) preg_replace('/^places=.*$/m', "places={$dir}/disk", $script, count: $replaced);
        $this->assertSame(1, $replaced, 'tests/Fixtures/fake-ssh looks for this line too');
        $process = new Process(['bash', '-s'], null, ['PATH' => "{$dir}/bin:".getenv('PATH')], "asroot() { \"\$@\"; }\n{$script}");
        $process->mustRun();
        $said = explode("\n", trim(str_replace($dir, '', $process->getOutput())));
        (new Process(['rm', '-rf', $dir]))->run();

        $find = fn (string $start) => array_values(preg_grep('/^'.preg_quote($start, '/').'/', $said) ?: []);
        $this->assertSame(['open=/disk/all', 'open=/disk/open'], $find('open='));
        $this->assertSame(['count-open=2'], $find('count-open='));
        $this->assertSame(['count-nobody=0'], $find('count-nobody='));
        $this->assertSame(['/disk/usr/bin/odd', '/disk/usr/bin/su', '/disk/usr/bin/sudo.x'], array_map(fn ($line) => substr((string) strrchr($line, ' '), 1), $find('extra=')));
        $this->assertCount(3, $find('is='));
        $this->assertSame(['package='.md5('disk/usr/bin/su').' util-linux /disk/usr/bin/su', 'package=- oddities /disk/usr/bin/odd'], $find('package='));
        $this->assertCount(3, $find('file=login:admin'));
        $this->assertCount(1, $find('file=secret 640'));
        $this->assertNotContains('slow=yes', $said);
    }
}
