<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\PackageSources;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class PackageSourcesTest extends TestCase
{
    private const FINE = <<<'TXT'
        read=yes
        file=/etc/apt/sources.list
        line=# deb http://old.example.com/ x main

        file=/etc/apt/sources.list.d/droplet-agent.list
        line=deb [signed-by=/usr/share/keyrings/droplet-agent-keyring.gpg] https://repos-droplet.digitalocean.com/apt/droplet-agent main main

        file=/etc/apt/sources.list.d/ubuntu.sources
        line=Types: deb
        line=URIs: http://sfo2.clouds.archive.ubuntu.com/ubuntu/
        line=Suites: resolute resolute-updates
        line=Signed-By: /usr/share/keyrings/ubuntu-archive-keyring.gpg
        line=
        line=Types: deb
        line=URIs: http://security.ubuntu.com/ubuntu
        line=Signed-By: /usr/share/keyrings/ubuntu-archive-keyring.gpg

        checked=yes http://security.ubuntu.com/ubuntu
        apt=Acquire::AllowInsecureRepositories "0";
        every=/etc/apt/trusted.gpg.d/ubuntu-keyring-2018-archive.gpg

        TXT;

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $entry
     */
    private function check(string $more = '', array $config = [], array $entry = []): Result
    {
        return (new PackageSources)->evaluate($this->server($entry, $config), new Output(self::FINE.$more));
    }

    private function list(string $line, string $file = 'x.list'): string
    {
        return "file=/etc/apt/sources.list.d/{$file}\nline=".str_replace("\n", "\nline=", $line)."\n";
    }

    public function test_all_is_well(): void
    {
        $result = $this->check();
        $this->assertSame([Status::Ok, '3, all signed and known: DigitalOcean, Ubuntu'], [$result->status, $result->message]);

        $says = fn (string $output) => (new PackageSources)->evaluate($this->server(), new Output($output))->status;
        $this->assertSame(Status::Skip, $says('sudo: a password is required'));
        $this->assertSame(Status::Skip, $says('no-apt=yes'));
        $this->assertSame(Status::Warn, $says("read=yes\n"), 'nothing read is not the same as nothing wrong');
    }

    public function test_a_source_that_is_not_signed(): void
    {
        foreach ([
            $this->list('deb [trusted=yes] https://a.example.com/apt x main'),
            $this->list('deb [arch=amd64 allow-insecure=yes] https://a.example.com/apt x main'),
            $this->list("Types: deb\nURIs: https://a.example.com/apt\nTrusted: Yes", 'x.sources'),
            $this->list('deb https://a.example.com/apt x main')."checked=no https://a.example.com/apt\n",
        ] as $more) {
            $result = $this->check($more, ['security.package_sources' => ['a.example.com']]);   // known, and still unsigned
            $this->assertSame([Status::Fail, 'a.example.com may install software as root, and its signature is not checked'], [$result->status, $result->message], $more);
            $this->assertStringContainsString('.disabled', (string) $result->hint);
        }
        $this->assertSame(Status::Fail, $this->check($this->list('deb [trusted=yes] http://archive.ubuntu.com/ubuntu x main'))->status);
    }

    public function test_a_source_nobody_knows(): void
    {
        $more = $this->list('deb [signed-by=/usr/share/keyrings/x.gpg] https://packages.example.com/apt x main');
        $result = $this->check($more);
        $this->assertSame([Status::Warn, 'packages.example.com may install software as root, and is not a source server-kit knows'], [$result->status, $result->message]);
        $this->assertStringContainsString('Run: composer server run --server=web -- sudo mv /etc/apt/sources.list.d/x.list /etc/apt/sources.list.d/x.list.disabled  (yours?', (string) $result->hint);
        $this->assertSame('4, all signed and known: DigitalOcean, Ubuntu, packages.example.com', $this->check($more, ['security.package_sources' => ['packages.example.com']])->message);

        foreach (['https://ubuntu.com.example.net/', 'https://notubuntu.com/', 'file:/srv/packages', 'https://ppa.launchpadcontent.net/anna/tools/ubuntu'] as $uri) {
            $this->assertSame(Status::Warn, $this->check($this->list("deb {$uri} x main"))->status, $uri);
        }
        foreach (['# deb https://b.example.com/ x', 'deb-src https://b.example.com/ x', "Types: deb\nURIs: https://b.example.com/\nEnabled: no"] as $off) {
            $this->assertSame(Status::Ok, $this->check($this->list($off, str_contains($off, 'Types') ? 'x.sources' : 'x.list'))->status, $off);
        }
        // A mirror that has to show Ubuntu's own signature.
        $this->assertSame(Status::Ok, $this->check($this->list('deb [signed-by=/usr/share/keyrings/ubuntu-archive-keyring.gpg] http://mirror.example.com/ubuntu x main'))->status);

        // One PPA is not all of them.
        $ppa = $this->list('deb https://ppa.launchpadcontent.net/anna/tools/ubuntu x main');
        $this->assertSame(Status::Ok, $this->check($ppa, ['security.package_sources' => ['ppa.launchpadcontent.net/anna/tools']])->status);
        $this->assertSame(Status::Warn, $this->check($ppa, ['security.package_sources' => ['ppa.launchpadcontent.net/ben/tools']])->status);
    }

    public function test_the_software_server_kit_installs_is_known(): void
    {
        $more = $this->list('deb [signed-by=/usr/share/keyrings/server-kit-redis.gpg] https://packages.redis.io/deb resolute main');
        $this->assertSame(Status::Warn, $this->check($more)->status);
        $this->assertSame(Status::Ok, $this->check($more, ['software_use' => ['redis'], 'software.redis' => ['apt_repo' => ['key' => 'https://packages.redis.io/gpg', 'line' => 'deb https://packages.redis.io/deb {codename} main']]])->status);
    }

    /** Turning one source off leaves the others in the same file on, and the command does what it says. */
    public function test_turning_one_of_several_off(): void
    {
        $file = sys_get_temp_dir().'/sk-src-'.bin2hex(random_bytes(4)).'.list';
        $text = "deb https://a.example.com/apt x main\ndeb http://archive.ubuntu.com/ubuntu x main\n";
        file_put_contents($file, $text);
        $hint = (string) $this->check("file={$file}\nline=".str_replace("\n", "\nline=", trim($text))."\n")->hint;
        $this->assertSame(1, preg_match('/^Run: composer server run --server=web -- (.+?)(  \(.*)?$/m', $hint, $m));
        // What the terminal hands over is what the server's shell runs.
        (new Process(['bash', '-c', "sudo() { \"\$@\"; }; eval {$m[1]}"]))->mustRun();
        $after = file_get_contents($file);
        unlink($file);
        $this->assertSame('# '.$text, $after);

        $shared = $this->check($this->list("Types: deb\nURIs: https://a.example.com/apt http://archive.ubuntu.com/ubuntu", 'x.sources'));
        $this->assertStringContainsString('Enabled: no', (string) $shared->hint);
    }

    public function test_apt_itself_the_keys_and_who_can_change_them(): void
    {
        foreach ([
            ['apt=APT::Get::AllowUnauthenticated "true";', Status::Fail, 'apt accepts packages that are not signed', 'AllowUnauthenticated "false";'],
            ["open=/etc/apt/sources.list.d\nopen=/etc/apt/x", Status::Fail, '/etc/apt/sources.list.d and 1 more: others can change', 'chmod go-w /etc/apt/sources.list.d /etc/apt/x'],
            ['every=/etc/apt/trusted.gpg.d/vendor.gpg', Status::Warn, 'vendor.gpg is trusted for every source', 'sudo mv /etc/apt/trusted.gpg.d/vendor.gpg /usr/share/keyrings/'],
        ] as [$more, $status, $why, $fix]) {
            $result = $this->check("{$more}\n");
            $this->assertSame($status, $result->status, $more);
            $this->assertStringContainsString($why, $result->message);
            $this->assertStringContainsString($fix, (string) $result->hint);
        }
    }

    /** What is read, from a folder of the test. */
    public function test_what_is_read(): void
    {
        $dir = sys_get_temp_dir().'/sk-apt-'.bin2hex(random_bytes(4));
        foreach (['bin', 'apt/sources.list.d', 'apt/trusted.gpg.d', 'keys'] as $folder) {
            mkdir("{$dir}/{$folder}", 0755, true);
        }
        file_put_contents("{$dir}/apt/sources.list.d/a.list", "deb [signed-by={$dir}/keys/a.gpg] https://me:secret@a.example.com/ x main");
        file_put_contents("{$dir}/apt/sources.list.d/b.sources", "Types: deb\nURIs: https://b.example.com/\n");
        file_put_contents("{$dir}/apt/sources.list.d/c.list.disabled", 'deb https://c.example.com/ x main');
        file_put_contents("{$dir}/apt/trusted.gpg", '');
        file_put_contents("{$dir}/apt/trusted.gpg.d/v.gpg", 'key');
        file_put_contents("{$dir}/keys/a.gpg", 'key');
        chmod("{$dir}/keys/a.gpg", 0666);
        file_put_contents("{$dir}/bin/apt-get", "#!/bin/bash\necho 'checked=no https://a.example.com/'\n");
        file_put_contents("{$dir}/bin/apt-config", "#!/bin/bash\necho 'APT::Get::AllowUnauthenticated \"1\";'; echo 'APT::Get::Other \"1\";'\n");
        array_map(fn ($name) => chmod("{$dir}/bin/{$name}", 0755), ['apt-get', 'apt-config']);

        // The test's files are not root's: only what everyone may change counts here.
        $script = str_replace(['/etc/apt', '! -user root -o '], ["{$dir}/apt", ''], (string) (new PackageSources)->command($this->server()));
        $process = new Process(['bash', '-s'], null, ['PATH' => "{$dir}/bin:".getenv('PATH')], "asroot() { \"\$@\"; }\n{$script}");
        $process->mustRun();
        $said = str_replace($dir, '', $process->getOutput());
        (new Process(['rm', '-rf', $dir]))->run();

        $this->assertStringNotContainsString('secret', $said);
        $this->assertStringNotContainsString('c.example.com', $said);
        $this->assertStringNotContainsString('Other', $said);
        foreach (['file=/apt/sources.list.d/a.list', 'line=deb [signed-by=/keys/a.gpg] https://a.example.com/ x main', 'line=URIs: https://b.example.com/', 'checked=no https://a.example.com/',
            'apt=APT::Get::AllowUnauthenticated "1";', 'every=/apt/trusted.gpg.d/v.gpg', 'open=/keys/a.gpg'] as $line) {
            $this->assertContains($line, explode("\n", $said));
        }
        $this->assertSame(1, substr_count($said, 'every='), 'an empty file has no keys');
        $this->assertSame(1, substr_count($said, 'open='));
    }
}
