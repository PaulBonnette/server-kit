<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\Accounts;
use PaulBonnette\ServerKit\Health\Checks\Listening;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** What could be a way in that nobody meant: a program that listens to others, and another login. */
class ListeningAndAccountsTest extends TestCase
{
    private const WEB = "listen tcp 22 ssh.service sshd\nlisten tcp 443 caddy.service caddy\nlisten tcp 80 caddy.service caddy\nlisten udp 443 caddy.service caddy\n";

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-acc-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/bin", 0755, true);
        mkdir("{$this->dir}/etc");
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

    private function bash(string $script): string
    {
        $process = new Process(['bash', '-c', "asroot() { \"\$@\"; }\n".str_replace('/etc/', "{$this->dir}/etc/", $script)], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $process->mustRun();

        return $process->getOutput();
    }

    private function web(array $logins = [], ?string $url = null): Server
    {
        $config = (array) config('server-kit');
        $config['firewall']['sources']['admin'] = ['198.51.100.7'];
        $config['security']['logins'] = $logins;
        $config['servers'] = ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'type' => 'laravel-caddy', 'source' => 'git@github.com:you/shop.git', 'url' => $url]];

        return (new ServerRepository($config))->find('web');
    }

    private function listening(string $output): Result
    {
        return (new Listening)->evaluate($this->web(), new Output($output));
    }

    private function accounts(string $output, array $logins = []): Result
    {
        return (new Accounts)->evaluate($this->web($logins), new Output("me=admin\nread=yes\n{$output}"));
    }

    public function test_what_listens_is_read_without_what_is_for_the_server_itself(): void
    {
        $this->stub('ss', <<<'SH'
        cat <<'OUT'
        udp   UNCONN 0      0          127.0.0.1:323        0.0.0.0:*    users:(("chronyd",pid=999999,fd=5))
        udp   UNCONN 0      0      127.0.0.53%lo:53         0.0.0.0:*    users:(("systemd-resolve",pid=999999,fd=16))
        udp   UNCONN 0      0            0.0.0.0:60999      0.0.0.0:*    users:(("node",pid=999999,fd=16))
        udp   UNCONN 0      0                  *:443              *:*    users:(("caddy",pid=999999,fd=8))
        tcp   LISTEN 0      4096         0.0.0.0:22         0.0.0.0:*    users:(("sshd",pid=999999,fd=3),("systemd",pid=1,fd=271))
        tcp   LISTEN 0      4096            [::]:22            [::]:*    users:(("sshd",pid=999999,fd=4),("systemd",pid=1,fd=272))
        tcp   LISTEN 0      70             [::1]:3306          [::]:*    users:(("mysqld",pid=999999,fd=21))
        tcp   LISTEN 0      70   [::ffff:127.0.0.1]:9000          *:*    users:(("java",pid=999999,fd=21))
        tcp   LISTEN 0      151         10.0.0.5:3306       0.0.0.0:*    users:(("mysqld",pid=999999,fd=22))
        tcp   LISTEN 0      5                  *:51000            *:*
        OUT
        SH);
        $lines = array_values(preg_grep('/^listen /', explode("\n", $this->bash((string) (new Listening)->command($this->web())))));
        sort($lines);
        $this->assertSame(['listen tcp 22 - sshd', 'listen tcp 3306 - mysqld', 'listen tcp 51000 - ', 'listen udp 443 - caddy'], $lines);
    }

    public function test_listening(): void
    {
        $result = $this->listening(self::WEB."listen udp 68 systemd-networkd.service systemd-network\n");
        $this->assertSame([Status::Ok, 'only caddy (443/tcp, 80/tcp, 443/udp), sshd (22/tcp)'], [$result->status, $result->message]);
        $other = $this->web(url: 'https://example.com:4430');
        $http3 = (new Listening)->evaluate($other, new Output("listen tcp 4430 caddy.service caddy\nlisten udp 4430 caddy.service caddy\n"));
        $this->assertSame([Status::Ok, 'only caddy (4430/tcp, 4430/udp)'], [$http3->status, $http3->message], 'HTTP/3 for a site on another port');
        $this->assertSame(Status::Warn, (new Listening)->evaluate($other, new Output("listen udp 5000 caddy.service caddy\n"))->status);
        $this->assertSame(Status::Ok, $this->listening("listen tcp 22 - systemd\n")->status, 'systemd starts sshd when someone connects');

        foreach ([
            ["listen tcp 3306 mysql.service mysqld\n", Status::Warn, 'mysqld (3306/tcp) listens to others, only the firewall stops them', "systemctl status 'mysql.service'"],
            ["listen tcp 51000 - \n", Status::Warn, 'an unknown program (51000/tcp) listens', 'sudo ss -tulnp'],
            ["listen tcp 8080 docker.service docker-proxy\n", Status::Fail, 'docker-proxy (8080/tcp) is open to everyone: Docker goes around the firewall', '127.0.0.1:8080'],
            ["listen udp 5353 avahi-daemon.service avahi-daemon\n", Status::Warn, 'avahi-daemon (5353/udp)', 'avahi-daemon'],
        ] as [$line, $status, $says, $fix]) {
            $result = $this->listening(self::WEB.$line);
            $this->assertSame($status, $result->status, $line);
            $this->assertStringContainsString($says, $result->message);
            $this->assertStringContainsString($fix, (string) $result->hint);
        }
        $this->assertSame(Status::Ok, $this->listening("pi=yes\n".self::WEB."listen udp 5353 avahi-daemon.service avahi-daemon\n")->status, "a Pi's name.local");

        $odd = $this->listening(str_replace('443 caddy.service caddy', '443 x.service python3', self::WEB));
        $this->assertSame(Status::Fail, $odd->status);
        $this->assertStringContainsString('python3 (443/tcp) is not the program expected there: caddy or nginx', $odd->message);

        $this->assertSame(Status::Skip, $this->listening('sudo: a password is required')->status);
        $this->assertSame(Status::Warn, $this->listening('')->status, 'nothing read is not the same as nothing open');
    }

    public function test_the_accounts_that_can_log_in_are_read(): void
    {
        $home = "{$this->dir}/home";
        foreach (['admin', 'ubuntu', 'closed', 'later'] as $user) {
            mkdir("{$home}/{$user}/.ssh", 0755, true);
            file_put_contents("{$home}/{$user}/.ssh/authorized_keys", "# mine\nssh-ed25519 AAAA you@laptop\n");
        }
        file_put_contents("{$this->dir}/etc/passwd", "root:x:0:0:root:/root:/bin/bash\ntoor:x:0:0::/root:/bin/bash\ndaemon:x:1:1::/:/usr/sbin/nologin\n"
            ."admin:x:1001:1001::{$home}/admin:/bin/bash\nubuntu:x:1000:1000:Ubuntu:{$home}/ubuntu:/bin/bash\nclosed:x:1003:1003::{$home}/closed:/bin/bash\nlater:x:1006:1006::{$home}/later:/bin/bash\n"
            ."deploy:x:1002:1002::{$home}/deploy:/bin/bash\nanna:x:1004:1004::{$home}/anna:/bin/bash\nopen:x:1005:1005::{$home}/open:/usr/sbin/nologin\n");
        file_put_contents("{$this->dir}/etc/shadow", "root:*:1::::::\nadmin:!:1:0:99999:7:::\nubuntu:!:1:0:99999:7:::\nclosed:!:1:0:99999:7::1:\nlater:!:1:0:99999:7::99999:\ndeploy:!:1:0:99999:7:::\nanna:\$y\$abc:1:0:99999:7:::\nopen::1:0:99999:7:::\n");
        $this->stub('id', '[ "$1" = -un ] && echo admin && exit; [ "$2" = ubuntu ] && echo "ubuntu sudo" || echo "$2"');
        $this->stub('sudo', '[ "$3" = admin ] && echo "User admin may run the following commands:" || echo "User $3 is not allowed to run sudo"');

        $this->assertSame([
            'me=admin', 'read=yes', 'root=toor', 'empty=open',
            'login=admin 1 no yes 1001', 'login=ubuntu 1 no yes 1000', 'login=later 1 no no 1006', 'login=anna 0 yes no 1004',
        ], explode("\n", trim($this->bash((string) (new Accounts)->command($this->web())))));
    }

    public function test_accounts(): void
    {
        $this->assertSame([Status::Ok, 'only admin can log in'], [$this->accounts("login=admin 2 no yes\n")->status, $this->accounts("login=admin 2 no yes\n")->message]);
        $this->assertSame(Status::Ok, $this->accounts("login=deploy 1 no no\n")->status, 'app-user says that');

        $result = $this->accounts("login=admin 2 no yes 1001\nlogin=ubuntu 1 no yes 1000\n");
        $this->assertSame([Status::Warn, 'ubuntu can also log in and become root'], [$result->status, $result->message]);
        $this->assertStringContainsString('composer server user --server=web --disable=ubuntu', (string) $result->hint);
        $this->assertStringContainsString('usermod --expiredate 1 --shell /usr/sbin/nologin git', (string) $this->accounts("login=git 1 no no 110\n")->hint, 'user --disable refuses a program\'s account');
        $this->assertSame('anna can also log in with a password', $this->accounts("login=anna 0 yes no\n")->message);
        $this->assertSame('only admin, anna can log in', $this->accounts("login=anna 1 no no\n", ['anna'])->message);

        $this->assertSame([Status::Fail, 'toor is a second root (user number 0)'], [$this->accounts("root=toor\n", ['toor'])->status, $this->accounts("root=toor\n")->message]);
        $this->assertSame(Status::Fail, $this->accounts("empty=open\n")->status);
        $this->assertSame(Status::Skip, $this->accounts('sudo: a password is required')->status);
        $this->assertSame(Status::Warn, (new Accounts)->evaluate($this->web(), new Output(''))->status);
    }
}
