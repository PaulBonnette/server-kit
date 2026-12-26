<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Console\TimedAnswer;
use PaulBonnette\ServerKit\Health\Checks\Access as AccessCheck;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Tests\TestCase;

class AccessTest extends TestCase
{
    private const KEY_A = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA laptop';

    private const KEY_B = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB backup';

    public function test_access_check_wants_a_backup_key(): void
    {
        $check = new AccessCheck;
        $server = $this->server();

        $one = $check->evaluate($server, new Output("user=deploy\nkeys=1"));
        $this->assertSame(Status::Warn, $one->status);
        $this->assertSame('deploy has 1 key: lose it and you lose SSH', $one->message);
        $this->assertStringContainsString('composer server key --server=', (string) $one->hint);

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("user=deploy\nkeys=2"))->status);
        $this->assertSame(Status::Warn, $check->evaluate($server, new Output("user=deploy\nkeys=0"))->status);

        $this->assertTrue($check->applies($this->server(config: ['security.min_keys' => 0])), 'the old setting hides nothing');
        $this->assertSame(Status::Warn, $check->evaluate($this->server(config: ['security.min_keys' => 1]), new Output("user=deploy\nkeys=1"))->status);
    }

    public function test_access_check_counts_keys_with_options_and_skips_comments(): void
    {
        $home = $this->home("# my keys\n\nfrom=\"198.51.100.0/24\" ".self::KEY_A."\n".self::KEY_B."\n");
        $out = $this->bash((new AccessCheck)->command($this->server()), $home);

        $this->assertStringContainsString('keys=2', $out);
    }

    public function test_add_key_appends_once_and_fixes_a_missing_newline(): void
    {
        $home = $this->home(self::KEY_A);   // no newline at the end

        $first = $this->bash(Access::addKey(self::KEY_B), $home);
        $second = $this->bash(Access::addKey(self::KEY_B), $home);

        $this->assertStringContainsString('step=key added', $first);
        $this->assertStringContainsString('step=that key is already installed', $second);
        $this->assertSame(self::KEY_A."\n".self::KEY_B."\n", file_get_contents("{$home}/.ssh/authorized_keys"));
        $this->assertSame('600', substr(sprintf('%o', fileperms("{$home}/.ssh/authorized_keys")), -3));
    }

    public function test_add_key_rejects_anything_but_one_public_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Access::addKey("ssh-ed25519 AAAA one\nssh-ed25519 AAAA two");
    }

    public function test_read_public_key_refuses_private_keys(): void
    {
        $this->expectExceptionMessage('never the private key');
        Access::readPublicKey('/tmp/id_ed25519');
    }

    public function test_list_keys_runs(): void
    {
        $out = $this->bash(Access::listKeys(), $this->home(self::KEY_A."\n"));
        $this->assertStringContainsString('count=1', $out);
    }

    public function test_manual_login_and_recovery_text(): void
    {
        $server = $this->server(['port' => 2222, 'identity' => '~/.ssh/work']);
        $this->assertSame('ssh -p 2222 -i ~/.ssh/work deploy@203.0.113.9', Access::manualLogin($server));

        $this->assertStringContainsString('web console', implode("\n", Access::recovery($server)));
        $this->assertStringContainsString('Recovery Console', implode("\n", Access::recovery($server)));
        $this->assertStringContainsString('the Droplet Console does, so the firewall can block it', implode("\n", Access::recovery($server)));
        $this->assertStringContainsString('SD card', implode("\n", Access::recovery($this->server(['type' => 'pi-python']))));
        $this->assertStringContainsString('ufw allow from <new IP>', implode("\n", Access::recovery($server)));
    }

    public function test_timed_answer(): void
    {
        [$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        fwrite($write, "yes\n");
        $this->assertSame('yes', TimedAnswer::read($read, 2));

        $started = microtime(true);
        $this->assertNull(TimedAnswer::read($read, 1), 'nothing typed');
        $this->assertGreaterThanOrEqual(0.9, microtime(true) - $started);

        $this->assertTrue(TimedAnswer::isYes('Y'));
        $this->assertFalse(TimedAnswer::isYes(''));
        $this->assertFalse(TimedAnswer::isYes(null));
    }

    private function home(string $authorizedKeys): string
    {
        $home = sys_get_temp_dir().'/sk-home-'.bin2hex(random_bytes(4));
        mkdir("{$home}/.ssh", 0700, true);
        file_put_contents("{$home}/.ssh/authorized_keys", $authorizedKeys);

        return $home;
    }

    private function bash(string $script, string $home): string
    {
        $process = proc_open(['bash', '-s'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['HOME' => $home, 'PATH' => getenv('PATH')]);
        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($process);
        $this->assertSame(0, $code, $err);

        return $out;
    }
}
