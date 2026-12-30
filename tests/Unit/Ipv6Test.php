<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Most cloud servers have an IPv6 address, used or not: it must not be a way in nobody looks after. */
class Ipv6Test extends TestCase
{
    private const UFW = "Status: active\nDefault: deny (incoming), allow (outgoing)\n\nTo                         Action      From\n--                         ------      ----\n"
        ."22/tcp                     ALLOW IN    198.51.100.0/24\n80/tcp                     ALLOW IN    Anywhere\n443                        ALLOW IN    Anywhere\n\n";

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-v6-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        Dns::$resolver = null;
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function stub(string $name, string $body): void
    {
        file_put_contents("{$this->dir}/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$this->dir}/{$name}", 0755);
    }

    private function firewall(string $output): Result
    {
        $config = ['firewall.sources' => ['admin' => ['198.51.100.0/24']]];

        return (new Checks\Firewall)->evaluate($this->server(['source' => 'git@github.com:you/shop.git'], $config), new Output(self::UFW.$output));
    }

    public function test_the_firewall_must_cover_a_public_ipv6_address(): void
    {
        $fine = $this->firewall("policy6=DROP\n");
        $says = fn (string $output) => str_contains($this->firewall($output)->message, 'IPv6');
        $this->assertStringNotContainsString('IPv6', $fine->message);

        foreach (['', "own6=2001:db8::9\npolicy6=DROP\n", "own6=fd00::1\npolicy6=ACCEPT\n", "policy6=ACCEPT\n"] as $output) {
            $this->assertFalse($says($output), $output);
        }

        $open = $this->firewall("own6=fd00::1\nown6=2001:db8::9\npolicy6=ACCEPT\n");
        $this->assertSame(Status::Fail, $open->status);
        $this->assertStringContainsString("the firewall doesn't cover IPv6: everything that listens is open at 2001:db8::9", $open->message);

        $unread = $this->firewall("own6=2001:db8::9\npolicy6=\n");
        $this->assertStringContainsString('could not be read', $unread->message);
    }

    public function test_the_fix_does_what_it_says(): void
    {
        file_put_contents("{$this->dir}/ufw.conf", "# Set to yes to apply rules to support IPv6\nIPV6=no\nDEFAULT_INPUT_POLICY=\"DROP\"\n");
        $this->stub('sudo', 'exec "$@"');
        $this->stub('ufw', "echo \"\$@\" > {$this->dir}/ran");
        $hint = (string) $this->firewall("own6=2001:db8::9\npolicy6=ACCEPT\n")->hint;
        $this->assertSame(1, preg_match('/^Run: composer server run --server=web -- (\'.*IPV6.*\')  \(/m', $hint, $m), $hint);
        // What the terminal hands over is what the server's shell runs.
        (new Process(['bash', '-c', 'bash -c '.str_replace('/etc/default/ufw', "{$this->dir}/ufw.conf", $m[1])], null, ['PATH' => "{$this->dir}:".getenv('PATH')]))->mustRun();
        $this->assertSame("# Set to yes to apply rules to support IPv6\nIPV6=yes\nDEFAULT_INPUT_POLICY=\"DROP\"\n", file_get_contents("{$this->dir}/ufw.conf"));
        $this->assertSame("reload\n", file_get_contents("{$this->dir}/ran"));
    }

    public function test_what_is_read_on_the_server(): void
    {
        $this->stub('ufw', 'echo "Status: active"');
        $this->stub('ip', "echo '2: eth0    inet6 2001:db8::9/64 scope global \\       valid_lft forever'; echo '3: eth1    inet6 fd00::5/64 scope global'");
        $this->stub('ip6tables', "echo '-P INPUT DROP'; echo '-A INPUT -j ufw6-before-input'");
        $run = function (string $script): string {
            $process = new Process(['bash', '-c', "asroot() { \"\$@\"; }\n{$script}"], null, ['PATH' => "{$this->dir}:".getenv('PATH')]);
            $process->mustRun();

            return $process->getOutput();
        };
        $this->assertSame("Status: active\nown6=2001:db8::9\nown6=fd00::5\npolicy6=DROP\n", $run((string) (new Checks\Firewall)->command($this->server())));
        $dns = $run((string) (new Checks\Dns)->command($this->server()));
        $this->assertSame("own6=2001:db8::9\nown6=fd00::5\n", $dns);
        $this->assertSame(['2001:db8::9'], Dns::own6($dns), 'only the public one');
    }

    public function test_an_ipv6_record_is_fine_when_it_is_the_servers_own(): void
    {
        $server = $this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']);
        $check = function (array $records, string $own) use ($server): Result {
            Dns::$resolver = fn (string $name) => $name === 'shop.example.com' ? $records : [];

            return (new Checks\Dns)->evaluate($server, new Output($own));
        };
        $both = ['203.0.113.9', '2001:db8::9'];
        $this->assertSame([Status::Ok, 'shop.example.com → 203.0.113.9, 2001:db8::9'], [$check($both, 'own6=2001:db8::9')->status, $check($both, 'own6=2001:db8::9')->message]);
        $this->assertSame(Status::Ok, $check($both, 'own6=2001:0db8:0:0::9')->status, 'the same address, written another way');
        foreach (['', 'own6=2001:db8::8'] as $own) {
            $other = $check($both, $own);
            $this->assertSame(Status::Warn, $other->status);
            $this->assertStringContainsString("also 2001:db8::9: if that isn't this server too, remove it", $other->message);
        }
        $this->assertSame(Status::Ok, $check(['203.0.113.9'], '')->status);
        $this->assertSame(Status::Fail, $check(['2001:db8::9'], 'own6=2001:db8::9')->status, 'visitors without IPv6 find nothing');
    }
}
