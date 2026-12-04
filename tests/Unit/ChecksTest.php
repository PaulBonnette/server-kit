<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;

class ChecksTest extends TestCase
{
    public function test_operating_system(): void
    {
        $check = new Checks\OperatingSystem;
        $out = new Output("id=ubuntu\nversion=26.04\npretty=Ubuntu 26.04 LTS\narch=x86_64\nkernel=7.0.0");

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), $out)->status);
        $this->assertSame(Status::Warn, $check->evaluate($this->server(), new Output("id=ubuntu\nversion=24.04\npretty=Ubuntu 24.04"))->status);
        $this->assertSame(Status::Ok, $check->evaluate($this->server(['role' => 'python']), new Output("id=debian\nversion=12\npretty=Debian GNU/Linux 12 (bookworm)"))->status);
    }

    public function test_pending_updates(): void
    {
        $check = new Checks\PendingUpdates;
        $now = time();

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), new Output("total=0\nsecurity=0\nlists={$now}\nnow={$now}"))->status);

        $result = $check->evaluate($this->server(), new Output("total=5\nsecurity=2\nlists={$now}\nnow={$now}\npkg=openssl\npkg=libssl3t64"));
        $this->assertSame(Status::Fail, $result->status);
        $this->assertSame(['openssl', 'libssl3t64'], $result->details);

        $this->assertSame(Status::Warn, $check->evaluate($this->server(), new Output('NO-APT'))->status);

        $stale = $now - 10 * 86400;
        $this->assertSame(Status::Warn, $check->evaluate($this->server(), new Output("total=0\nsecurity=0\nlists={$stale}\nnow={$now}"))->status);
    }

    public function test_reboot_required(): void
    {
        $check = new Checks\RebootRequired;
        $now = time();

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), new Output("now={$now}\nuptime=3600"))->status);
        $this->assertSame(Status::Warn, $check->evaluate($this->server(), new Output("now={$now}\nuptime=3600\nsince=".($now - 86400)))->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), new Output("now={$now}\nuptime=3600\nsince=".($now - 30 * 86400)."\npkg=linux-image"))->status);
    }

    public function test_disk_space(): void
    {
        $check = new Checks\DiskSpace;
        $ok = new Output('/dev/vda1  50620216 20000000 30603832  40% /');
        $full = new Output('/dev/vda1  50620216 46000000  4603832  91% /');

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), $ok)->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), $full)->status);
    }

    public function test_firewall_check_uses_config_and_handles_sudo(): void
    {
        $check = new Checks\Firewall;
        $server = $this->server(config: [
            'firewall.sources' => ['office' => ['198.51.100.10']],
            'firewall.rules' => [['port' => 22, 'proto' => 'tcp', 'from' => ['office']]],
            'firewall.ssh_min_sources' => 0,
        ]);

        $ok = new Output("Status: active\nDefault: deny (incoming), allow (outgoing)\n\nTo  Action  From\n--  ------  ----\n22/tcp   ALLOW IN   198.51.100.10\n");
        $open = new Output("Status: active\nDefault: deny (incoming), allow (outgoing)\n\nTo  Action  From\n--  ------  ----\n22/tcp   ALLOW IN   198.51.100.10\n3306/tcp   ALLOW IN   Anywhere\n");

        $this->assertSame(Status::Ok, $check->evaluate($server, $ok)->status);

        $result = $check->evaluate($server, $open);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('3306/tcp open to ANY', $result->message);

        $this->assertSame(Status::Skip, $check->evaluate($server, new Output('sudo: a password is required'))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('Status: inactive'))->status);
    }

    public function test_ssh_open_to_everyone_always_fails(): void
    {
        $check = new Checks\Firewall;
        $ufw = fn (string $rules) => new Output("Status: active\nDefault: deny (incoming), allow (outgoing)\n\nTo  Action  From\n--  ------  ----\n{$rules}");
        $everyone = $ufw("22/tcp   ALLOW IN   Anywhere\n80/tcp   ALLOW IN   Anywhere\n443/tcp   ALLOW IN   Anywhere\n");

        // The default: SSH only from the admin source (SERVER_KIT_SSH_FROM).
        $mine = $this->server(config: ['firewall.sources.admin' => ['198.51.100.7', '203.0.113.0/24']]);
        $ok = $ufw("22/tcp   ALLOW IN   198.51.100.7\n22/tcp   ALLOW IN   203.0.113.0/24\n80/tcp   ALLOW IN   Anywhere\n443/tcp   ALLOW IN   Anywhere\n");
        $this->assertSame(Status::Ok, $check->evaluate($mine, $ok)->status);

        // Only one address: a warning, since a new home IP would lock you out.
        $one = $ufw("22/tcp   ALLOW IN   198.51.100.7\n80/tcp   ALLOW IN   Anywhere\n443/tcp   ALLOW IN   Anywhere\n");
        $single = $check->evaluate($this->server(config: ['firewall.sources.admin' => ['198.51.100.7']]), $one);
        $this->assertSame(Status::Warn, $single->status);
        $this->assertSame("SSH is allowed only from 198.51.100.7: if that IP changes, you're locked out", $single->message);
        $this->assertStringContainsString('second address or range', (string) $single->hint);
        // A range is enough, and the warning can be switched off.
        $range = $ufw("22/tcp   ALLOW IN   198.51.100.0/24\n80/tcp   ALLOW IN   Anywhere\n443/tcp   ALLOW IN   Anywhere\n");
        $this->assertSame(Status::Ok, $check->evaluate($this->server(config: ['firewall.sources.admin' => ['198.51.100.0/24']]), $range)->status);
        $this->assertSame(Status::Ok, $check->evaluate($this->server(config: ['firewall.sources.admin' => ['198.51.100.7'], 'firewall.ssh_min_sources' => 0]), $one)->status);

        $result = $check->evaluate($mine, $everyone);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('SSH (22/tcp) is open to everyone', $result->message);
        $this->assertSame('Allow SSH only from your addresses: composer server setup --server=web --no-upgrade', $result->hint);

        // Even when the config itself opens SSH to everyone...
        $config = ['firewall.rules' => [
            ['port' => 22, 'proto' => 'tcp', 'from' => ['any']],
            ['port' => 80, 'proto' => 'tcp', 'from' => ['any']],
            ['port' => 443, 'proto' => 'tcp', 'from' => ['any']],
        ]];
        $this->assertSame(Status::Fail, $check->evaluate($this->server(config: $config), $everyone)->status);
        // ...unless that is switched on on purpose.
        $this->assertSame(Status::Ok, $check->evaluate($this->server(config: $config + ['firewall.ssh_from_anywhere' => true]), $everyone)->status);

        // Nothing set and SSH open to everyone (a server set up before this rule): one message, one cause.
        $unset = $check->evaluate($this->server(config: ['firewall.sources.admin' => []]), $everyone);
        $this->assertSame(Status::Fail, $unset->status);
        $this->assertSame('SERVER_KIT_SSH_FROM is not set, so SSH is open to everyone', $unset->message);
        $this->assertSame('Allow SSH only from your addresses: composer server setup --server=web --no-upgrade', $unset->hint);
        $this->assertContains('✗ 22/tcp open to ANY, not in config', $unset->details);

        // Nothing set and no SSH rule: nobody could get in once the rules are applied.
        $nobody = $check->evaluate($this->server(config: ['firewall.sources.admin' => []]), $ufw("80/tcp   ALLOW IN   Anywhere\n443/tcp   ALLOW IN   Anywhere\n"));
        $this->assertSame(Status::Fail, $nobody->status);
        $this->assertSame('SERVER_KIT_SSH_FROM is not set, so no one can SSH in once the firewall rules are applied', $nobody->message);

        // A non-standard SSH port is what counts.
        $this->assertSame(Status::Fail, $check->evaluate($this->server(['port' => 2222], ['firewall.ssh_from_anywhere' => false]), $ufw("2222/tcp   ALLOW IN   Anywhere\n"))->status);
    }

    public function test_ssh_config(): void
    {
        $check = new Checks\SshConfig;
        $line = fn (string $pw = 'no', string $kbd = 'no', string $root = 'no', string $empty = 'no') => new Output(
            "passwordauthentication {$pw}\nkbdinteractiveauthentication {$kbd}\npermitemptypasswords {$empty}\npermitrootlogin {$root}\npubkeyauthentication yes"
        );

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), $line())->status);

        $password = $check->evaluate($this->server(), $line(pw: 'yes'));
        $this->assertSame(Status::Fail, $password->status);
        $this->assertStringContainsString('password login is allowed', $password->message);
        $this->assertSame('Run: composer server user --server=web', $password->hint);

        $this->assertSame(Status::Fail, $check->evaluate($this->server(), $line(kbd: 'yes'))->status, 'PAM password login');
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), $line(empty: 'yes'))->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), $line(root: 'yes'))->status);
        $this->assertSame(Status::Warn, $check->evaluate($this->server(), $line(root: 'prohibit-password'))->status, 'root with a key');
        $this->assertSame(Status::Skip, $check->evaluate($this->server(), new Output('sudo: a password is required'))->status);
    }

    public function test_admin_user(): void
    {
        $check = new Checks\AdminUser;

        $root = $check->evaluate($this->server(), new Output("user=root\nuid=0\nsudo=root\nkeys=1"));
        $this->assertSame(Status::Fail, $root->status);
        $this->assertStringContainsString('logging in as root', $root->message);
        $this->assertStringContainsString('composer server user --server=web', $root->hint);

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), new Output("user=deploy\nuid=1000\nsudo=nopasswd\nkeys=2"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), new Output("user=deploy\nuid=1000\nsudo=password\nkeys=1"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), new Output("user=deploy\nuid=1000\nsudo=none\nkeys=1"))->status);
    }

    public function test_services(): void
    {
        $check = new Checks\Services;
        $server = $this->server(config: ['standards.services' => ['nginx', 'php8.4-fpm']]);

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("nginx=active\nphp8.4-fpm=active"))->status);
        $result = $check->evaluate($server, new Output("nginx=active\nphp8.4-fpm=failed"));
        $this->assertSame(Status::Fail, $result->status);
        $this->assertSame('php8.4-fpm is failed', $result->message);
    }

    public function test_php_version_and_extensions(): void
    {
        $check = new Checks\Php;
        $server = $this->server(config: ['standards.php' => ['version' => '8.4', 'extensions' => ['mbstring', 'intl']]]);

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("version=8.4.12\next=Core\next=mbstring\next=intl"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("version=8.3.20\next=mbstring\next=intl"))->status);
        $this->assertStringContainsString('missing extensions: intl', $check->evaluate($server, new Output("version=8.4.1\next=mbstring"))->message);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('NO-PHP'))->status);
    }

    public function test_app_environment(): void
    {
        $check = new Checks\AppEnvironment;
        $server = $this->server(['path' => '/var/www/app']);

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("APP_ENV=production\nAPP_DEBUG=false"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("APP_ENV=production\nAPP_DEBUG=true"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("APP_ENV=local\nAPP_DEBUG=false"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('NO-ENV=/var/www/app/.env'))->status);
        $this->assertFalse($check->applies($this->server()));
    }

    public function test_jobs(): void
    {
        $check = new Checks\Jobs;
        $server = $this->server(config: ['jobs' => ['sensor-upload.service' => '15 minutes']]);
        $now = time();

        $ok = new Output("now={$now}\n@unit=sensor-upload.service\nLoadState=loaded\nResult=success\nExecMainStatus=0\nExecMainExitTimestamp=@".($now - 120));
        $old = new Output("now={$now}\n@unit=sensor-upload.service\nLoadState=loaded\nResult=success\nExecMainStatus=0\nExecMainExitTimestamp=@".($now - 3600));
        $failed = new Output("now={$now}\n@unit=sensor-upload.service\nLoadState=loaded\nResult=exit-code\nExecMainStatus=1\nExecMainExitTimestamp=@".($now - 60));
        $missing = new Output("now={$now}\n@unit=sensor-upload.service\nLoadState=not-found\nResult=success\nExecMainStatus=0\nExecMainExitTimestamp=");

        $this->assertSame(Status::Ok, $check->evaluate($server, $ok)->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, $old)->status);
        $this->assertStringContainsString('last run failed', $check->evaluate($server, $failed)->message);
        $this->assertStringContainsString('not found', $check->evaluate($server, $missing)->message);
    }

    public function test_python(): void
    {
        $check = new Checks\Python;
        $server = $this->server(['role' => 'python', 'path' => '/home/pi/app'], ['python.version' => '3.11']);

        $this->assertStringContainsString("'/home/pi/app/.venv'", $check->command($server));

        $ok = $check->evaluate($server, new Output("system=3.13.5\nvenv=3.13.5\npip=ok"));
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertSame('python3 3.13.5, venv 3.13.5, dependencies ok', $ok->message);

        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("system=3.9.2\nvenv=3.9.2\npip=ok"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('NO-PYTHON=1'))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('NO-VENV=/home/pi/app/.venv'))->status);
        $this->assertSame(Status::Warn, $check->evaluate($server, new Output("system=3.13.5\nvenv=3.13.5\npip=missing"))->status);

        $broken = $check->evaluate($server, new Output("system=3.13.5\nvenv=3.13.5\npip=broken\nproblem=flask 3.1.0 has requirement werkzeug>=3.1, but you have werkzeug 2.0.0."));
        $this->assertSame(Status::Fail, $broken->status);
        $this->assertSame(['flask 3.1.0 has requirement werkzeug>=3.1, but you have werkzeug 2.0.0.'], $broken->details);

        // Without a path there is no venv to look at: only the system python is checked.
        $this->assertStringNotContainsString('.venv', $check->command($this->server(['role' => 'python'])));
    }

    public function test_backup_age(): void
    {
        $check = new Checks\BackupAge;
        $server = $this->server(config: ['backups' => ['path' => '/var/backups/app', 'max_age' => '26 hours']]);
        $now = time();

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("now={$now}\ncount=3\nnewest=".($now - 3600).' 5242880 /var/backups/app/2026-12-02.zip'))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("now={$now}\ncount=3\nnewest=".($now - 3 * 86400).' 5242880 /var/backups/app/old.zip'))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("now={$now}\ncount=0"))->status);
        $this->assertFalse($check->applies($this->server()));
    }
}
