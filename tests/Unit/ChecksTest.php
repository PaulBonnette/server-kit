<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Deploy\SiteCheck;
use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Health\Checks\HttpOk;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Health\UnattendedLog;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\SupportedOs;
use PaulBonnette\ServerKit\Tests\TestCase;

class ChecksTest extends TestCase
{
    public function test_operating_system(): void
    {
        $check = new Checks\OperatingSystem;
        $out = new Output("id=ubuntu\nversion=26.04\npretty=Ubuntu 26.04 LTS\narch=x86_64\nkernel=7.0.0");

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), $out)->status);
        $this->assertSame(Status::Ok, $check->evaluate($this->server(), new Output("id=ubuntu\nversion=26.10\npretty=Ubuntu 26.10"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), new Output("id=ubuntu\nversion=24.04\npretty=Ubuntu 24.04"))->status);
        $this->assertSame(Status::Ok, $check->evaluate($this->server(['type' => 'pi-python']), new Output("id=debian\nversion=13\npretty=Debian GNU/Linux 13 (trixie)\narch=aarch64\npackages=arm64"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(['type' => 'pi-python']), new Output("id=debian\nversion=12\npretty=Debian GNU/Linux 12 (bookworm)"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), new Output("id=fedora\nversion=44\npretty=Fedora 44"))->status);
    }

    public function test_supported_systems(): void
    {
        $this->assertNull(SupportedOs::problem('ubuntu', '26.04'));
        $this->assertNull(SupportedOs::problem('ubuntu', '28.04'));
        $this->assertNull(SupportedOs::problem('debian', '14'));
        $this->assertStringContainsString("isn't supported", (string) SupportedOs::problem('raspbian', '13'));
        $pi = fn (string $id, string $version, string $arch) => SupportedOs::problem($id, $version, '', true, $arch);
        $this->assertNull($pi('debian', '13', 'arm64'));
        $this->assertNull($pi('debian', '13', 'aarch64'));
        foreach ([['debian', '13', 'armhf'], ['debian', '12', 'arm64'], ['debian', '14', 'arm64'], ['ubuntu', '26.04', 'arm64'], ['raspbian', '13', 'armhf']] as [$id, $version, $arch]) {
            $this->assertStringContainsString('a Pi needs Debian GNU/Linux 13 (trixie), 64-bit (aarch64)', (string) $pi($id, $version, $arch), "{$id} {$version} {$arch}");
        }
        $this->assertSame('Ubuntu 25.10 is too old: server-kit needs Ubuntu 26.04 or later, or Debian 13 or later.', SupportedOs::problem('ubuntu', '25.10', 'Ubuntu 25.10'));
        $this->assertStringContainsString("isn't supported", (string) SupportedOs::problem('centos', '9'));
        $this->assertStringContainsString('too old', (string) SupportedOs::problem('debian', ''));
    }

    public function test_pending_updates(): void
    {
        $check = new Checks\PendingUpdates;
        $now = time();

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), new Output("total=0\nsecurity=0\nlists={$now}\nnow={$now}"))->status);

        $result = $check->evaluate($this->server(), new Output("total=5\nsecurity=2\nlists={$now}\nnow={$now}\npkg=openssl\npkg=libssl3t64"));
        $this->assertSame(Status::Warn, $result->status, 'no automatic run yet (no log)');
        $this->assertSame(['openssl', 'libssl3t64'], $result->details);

        $this->assertSame(Status::Warn, $check->evaluate($this->server(), new Output('NO-APT'))->status);

        $stale = $now - 10 * 86400;
        $this->assertSame(Status::Warn, $check->evaluate($this->server(), new Output("total=0\nsecurity=0\nlists={$stale}\nnow={$now}"))->status);
    }

    /** The log as on a real server: a run cut short, then two that found nothing. */
    private const UU_LOG = <<<'LOG'
    uutz=+0000
    uu|2026-12-07 06:30:02,000 INFO Starting unattended upgrades script
    uu|2026-12-07 06:30:24,250 INFO Packages that are kept back: 
    uu|2026-12-07 06:30:24,604 INFO No packages found that can be upgraded unattended and no pending auto-removals
    uu|2026-12-07 08:06:59,313 INFO Starting unattended upgrades script
    uu|2026-12-08 06:15:41,935 INFO Starting unattended upgrades script
    uu|2026-12-08 06:15:43,225 INFO No packages found that can be upgraded unattended and no pending auto-removals
    uu|2026-12-08 16:33:01,670 INFO Starting unattended upgrades script
    LOG;

    public function test_unattended_log_runs(): void
    {
        $log = UnattendedLog::fromOutput(new Output(self::UU_LOG));
        $this->assertCount(4, $log->runs);
        $this->assertSame([null, null], [$log->runs[1]['result'], $log->runs[3]['result']], 'cut short, and still running');
        $this->assertSame(strtotime('2026-12-08 06:15:41 UTC'), $log->lastFinished()['start']);
        $this->assertSame('nothing to install', UnattendedLog::describe($log->lastFinished()));

        $later = UnattendedLog::fromOutput(new Output("uutz=-0500\nuu|2026-12-08 06:00:00,1 INFO Starting unattended upgrades script\nuu|2026-12-08 06:00:09,1 INFO Packages that will be upgraded: libzstd1 zstd\nuu|2026-12-08 06:01:00,1 INFO All upgrades installed"));
        $this->assertSame(strtotime('2026-12-08 11:00:00 UTC'), $later->runs[0]['start'], 'the log is in the server\'s time zone');
        $this->assertSame('installed 2 updates', UnattendedLog::describe($later->runs[0]));
    }

    public function test_pending_security_updates_are_judged_by_the_automatic_runs(): void
    {
        $check = new Checks\PendingUpdates;
        $ran = strtotime('2026-12-08 06:15:41 UTC');
        $now = $ran + 10 * 3600;
        $pending = "total=12\nsecurity=12\nnow={$now}\npkg=libexpat1\n";
        $result = fn (string $more) => $check->evaluate($this->server(), new Output($pending.$more));

        $new = $result('lists='.($ran + 3600)."\n".self::UU_LOG);
        $this->assertSame(Status::Ok, $new->status, 'published after this morning\'s run, which ended well: nothing to do');
        $this->assertNull($new->hint, 'no install command: the next run does it');
        $this->assertSame('12 security updates pending (12 total), new since the automatic run 10h ago: the next run installs them', $new->message);

        $seen = $result('lists='.($ran - 3600)."\n".self::UU_LOG);
        $this->assertSame(Status::Fail, $seen->status, 'the run had the same lists and left them');
        $this->assertStringContainsString("had them and didn't install them", $seen->message);
        $this->assertStringContainsString('sudo tail -40 /var/log/unattended-upgrades/unattended-upgrades.log', (string) $seen->hint);
        $this->assertStringContainsString('sudo apt-get -y dist-upgrade', (string) $seen->hint);

        $kept = $result('lists='.($ran + 3600)."\n".self::UU_LOG."\nuu|2026-12-08 16:34:00,1 INFO Packages that are kept back: login.defs passwd\nuu|2026-12-08 16:34:01,1 INFO No packages found that can be upgraded unattended");
        $this->assertSame(Status::Fail, $kept->status, 'a package it keeps skipping fails at once, not days later');
        $this->assertStringContainsString('kept back login.defs, passwd', $kept->message);

        $error = $result('lists='.($ran + 3600)."\n".self::UU_LOG."\nuu|2026-12-08 16:34:00,1 ERROR Installing the upgrades failed!");
        $this->assertSame(Status::Fail, $error->status);
        $this->assertContains('Installing the upgrades failed!', $error->details);

        $old = $check->evaluate($this->server(), new Output("total=12\nsecurity=12\nnow=".($ran + 40 * 3600)."\nlists=".($ran + 39 * 3600)."\n".self::UU_LOG));
        $this->assertSame(Status::Fail, $old->status, 'runs keep getting cut short');
        $this->assertStringContainsString('no automatic run has finished since', $old->message);

        $this->assertSame(Status::Fail, $result("lists={$now}\nuutz=+0000\nuu|2026-12-08 06:15:41,1 INFO Starting unattended upgrades script")->status, 'none ever finished');
        $this->assertSame(Status::Warn, $result("lists={$now}\nuutz=+0000")->status, 'a new server: no run yet');
        $this->assertSame(Status::Fail, $result("lists={$now}\nsudo: a password is required")->status, "can't tell without the log");
    }

    public function test_auto_updates_says_what_the_last_run_did(): void
    {
        $check = new Checks\UnattendedUpgrades;
        $on = "installed=1\nperiodic=1\ntimer=active\n";
        $ran = strtotime('2026-12-08 06:15:41 UTC');

        $ok = $check->evaluate($this->server(), new Output($on.'now='.($ran + 10 * 3600)."\n".self::UU_LOG));
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertSame('on, last ran 10h ago: nothing to install', $ok->message);

        $this->assertSame('on, no run yet', $check->evaluate($this->server(), new Output($on."now={$ran}\nuutz=+0000"))->message);
        $this->assertSame(Status::Warn, $check->evaluate($this->server(), new Output($on.'now='.($ran + 5 * 86400)."\n".self::UU_LOG))->status, 'nothing finished in days');
        $kept = $check->evaluate($this->server(), new Output($on.'now='.($ran + 3600)."\n".self::UU_LOG."\nuu|2026-12-08 16:34:00,1 INFO Packages that are kept back: passwd"));
        $this->assertSame(Status::Warn, $kept->status);
        $this->assertStringContainsString('kept back passwd', $kept->message);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), new Output("installed=1\nperiodic=0\ntimer=active"))->status);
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
            'services.ssh' => ['22/tcp' => 'office'],
            'firewall.ssh_min_sources' => 0,
            'standards.services' => ['ssh'],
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
        $everyone = $ufw("22/tcp   ALLOW IN   Anywhere\n443/tcp   ALLOW IN   Anywhere\n");

        // The default: SSH only from the admin source (SERVER_KIT_SSH_FROM).
        $mine = $this->server(config: ['firewall.sources.admin' => ['198.51.100.7', '203.0.113.0/24']]);
        $ok = $ufw("22/tcp   ALLOW IN   198.51.100.7\n22/tcp   ALLOW IN   203.0.113.0/24\n443/tcp   ALLOW IN   Anywhere\n");
        $this->assertSame(Status::Ok, $check->evaluate($mine, $ok)->status);

        // Only one address: a warning, since a new home IP would lock you out.
        $one = $ufw("22/tcp   ALLOW IN   198.51.100.7\n443/tcp   ALLOW IN   Anywhere\n");
        $single = $check->evaluate($this->server(config: ['firewall.sources.admin' => ['198.51.100.7']]), $one);
        $this->assertSame(Status::Warn, $single->status);
        $this->assertSame("SSH is allowed only from 198.51.100.7: if that IP changes, you're locked out", $single->message);
        $this->assertStringContainsString('second address or range', (string) $single->hint);
        // A range is enough, and the warning can be switched off.
        $range = $ufw("22/tcp   ALLOW IN   198.51.100.0/24\n443/tcp   ALLOW IN   Anywhere\n");
        $this->assertSame(Status::Ok, $check->evaluate($this->server(config: ['firewall.sources.admin' => ['198.51.100.0/24']]), $range)->status);
        $this->assertSame(Status::Ok, $check->evaluate($this->server(config: ['firewall.sources.admin' => ['198.51.100.7'], 'firewall.ssh_min_sources' => 0]), $one)->status);

        $result = $check->evaluate($mine, $everyone);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('SSH (22/tcp) is open to everyone', $result->message);
        $this->assertSame('Allow SSH only from your addresses: composer server setup --server=web --no-upgrade', $result->hint);

        // Even when the config itself opens SSH to everyone...
        $config = ['services.ssh' => ['22/tcp' => 'any']];
        $this->assertSame(Status::Fail, $check->evaluate($this->server(config: $config), $everyone)->status);
        // ...unless that is switched on on purpose.
        $this->assertSame(Status::Ok, $check->evaluate($this->server(config: $config + ['firewall.ssh_from_anywhere' => true]), $everyone)->status);

        // Nothing set and SSH open to everyone (a server set up before this rule): one message, one cause.
        $unset = $check->evaluate($this->server(config: ['firewall.sources.admin' => []]), $everyone);
        $this->assertSame(Status::Fail, $unset->status);
        $this->assertSame('SERVER_KIT_SSH_FROM is not set, so SSH is open to everyone', $unset->message);
        $this->assertSame('Allow SSH only from your addresses: composer server setup --server=web --no-upgrade', $unset->hint);
        $this->assertContains('✗ 22/tcp open to ANY, not in config', $unset->details);

        // A port the config opens but the firewall doesn't: says how to open it.
        $forwarding = $this->server(['url' => 'shop.example.com:80,443', 'source' => 'git@github.com:you/shop.git']);
        $closed = $check->evaluate($forwarding, $ufw("22/tcp   ALLOW IN   198.51.100.7\n443/tcp   ALLOW IN   Anywhere\n"));
        $this->assertStringContainsString('80/tcp not allowed from ANY', $closed->message);
        $this->assertStringContainsString('composer server setup --server=web --no-upgrade', (string) $closed->hint);

        // Nothing set and no SSH rule: nobody could get in once the rules are applied.
        $nobody = $check->evaluate($this->server(config: ['firewall.sources.admin' => []]), $ufw("443/tcp   ALLOW IN   Anywhere\n"));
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
        $noAdmin = $check->evaluate($this->server(), new Output('sudo: a password is required'));
        $this->assertSame(Status::Fail, $noAdmin->status);
        $this->assertStringContainsString('no admin login yet', $noAdmin->message);
        $this->assertStringContainsString('composer server setup --server=web', (string) $noAdmin->hint);
    }

    public function test_admin_user(): void
    {
        $check = new Checks\AdminUser;

        $root = $check->evaluate($this->server(), new Output("user=root\nuid=0\nsudo=root\nkeys=1"));
        $this->assertSame(Status::Fail, $root->status);
        $this->assertStringContainsString('logging in as root', $root->message);
        $this->assertStringContainsString('composer server user --server=web', $root->hint);

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), new Output("user=admin\nuid=1000\nsudo=nopasswd\nkeys=2"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), new Output("user=admin\nuid=1000\nsudo=password\nkeys=1"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($this->server(), new Output("user=admin\nuid=1000\nsudo=none\nkeys=1"))->status);

        $app = $check->evaluate($this->server(), new Output("user=deploy\nuid=1000\nsudo=nopasswd\nkeys=2"));
        $this->assertSame(Status::Fail, $app->status, 'logging in as the app user, which has sudo');
        $this->assertStringContainsString('the app user', $app->message);
        $this->assertSame(Status::Ok, $check->evaluate($this->server(['type' => 'pi-python']), new Output("user=deploy\nuid=1000\nsudo=nopasswd\nkeys=2"))->status, 'python: no app user');
    }

    public function test_app_user(): void
    {
        $check = new Checks\AppUser;
        $server = $this->server(['path' => '/var/www/app']);

        $this->assertFalse($check->applies($this->server(['type' => 'pi-python'])));
        $this->assertStringContainsString("u='deploy'", $check->command($server));

        $ok = $check->evaluate($server, new Output("exists=yes\ngroups=\nsudo=no\nkeys=0\nowner=deploy"));
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertSame('deploy: no sudo, no SSH login, owns /var/www/app', $ok->message);

        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('exists=no'))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("exists=yes\ngroups=\nsudo=yes\nkeys=0\nowner=deploy"))->status, 'a sudoers rule');
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("exists=yes\ngroups=sudo \nsudo=no\nkeys=0\nowner=deploy"))->status, 'the sudo group');
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("exists=yes\ngroups=\nsudo=no\nkeys=0\nowner=admin"))->status, 'someone else owns the app');
        $this->assertSame(Status::Warn, $check->evaluate($server, new Output("exists=yes\ngroups=\nsudo=no\nkeys=2\nowner=deploy"))->status, 'can log in over SSH');
        $this->assertSame(Status::Skip, $check->evaluate($server, new Output("exists=yes\ngroups=\nsudo: a password is required"))->status);
    }

    public function test_storage(): void
    {
        $check = new Checks\Storage;
        $server = $this->server(['path' => '/var/www/app']);
        $clean = "umask.php8.5-fpm=0007\ngroup=0\ndirs=0\nfiles=0\nowner=0\ncache=0\nviews=0";

        $this->assertFalse($check->applies($this->server(['type' => 'pi-python', 'path' => '/home/pi/app'])));
        $this->assertStringContainsString('! -perm -2770', $check->command($server));

        $ok = $check->evaluate($server, new Output($clean));
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertSame('storage www-data, bootstrap/cache deploy, all group-writable for both', $ok->message);
        $this->assertSame(Status::Skip, $check->evaluate($server, new Output("umask.php8.5-fpm=0022\nnone=yes"))->status);
        $this->assertSame(Status::Skip, $check->evaluate($server, new Output('sudo: a password is required'))->status);

        $log = $check->evaluate($server, new Output(str_replace('files=0', "files=4\nfiles.at=storage/logs/laravel.log\nfiles.at=storage/a\nfiles.at=storage/b", $clean)));
        $this->assertSame(Status::Fail, $log->status, 'PHP-FPM or the scheduler would fail writing it');
        $this->assertSame("4 files the group can't write: storage/logs/laravel.log, storage/a, storage/b, …", $log->message);
        $this->assertStringContainsString('composer server deploy --server=web', (string) $log->hint);

        $views = $check->evaluate($server, new Output(str_replace('views=0', "views=1\nviews.at=storage/framework/views/x.php", $clean)));
        $this->assertSame(Status::Fail, $views->status);
        $this->assertStringContainsString('touch()', $views->message);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output(str_replace('owner=0', "owner=1\nowner.at=storage/logs/x.log", $clean)))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output(str_replace('dirs=0', "dirs=1\ndirs.at=storage/logs", $clean)))->status);

        $this->assertStringNotContainsString('filesystems.php', (string) $log->hint, 'storage/logs is not a disk');
        $uploads = $check->evaluate($server, new Output(str_replace('dirs=0', "dirs=2\ndirs.at=storage/app/public/documents\ndirs.at=storage/app/private/livewire-tmp", $clean)));
        $this->assertSame(Status::Fail, $uploads->status, 'the app user can\'t write what PHP saved');
        $this->assertStringContainsString("in config/filesystems.php give the local and public disks\n  'permissions' =>", (string) $uploads->hint, 'a deploy alone only fixes them until the next upload');
        $this->assertStringContainsString('composer server deploy', (string) $uploads->hint);

        $umask = $check->evaluate($server, new Output(str_replace('=0007', '=0022', $clean)));
        $this->assertSame(Status::Warn, $umask->status, 'PHP-FPM makes files the app user cannot write');
        $this->assertStringContainsString('composer server setup', (string) $umask->hint);
    }

    public function test_services(): void
    {
        $check = new Checks\Services;
        $server = $this->server(config: ['standards.services' => ['nginx', 'php8.4-fpm']]);

        $ok = $check->evaluate($server, new Output("nginx=active\nphp8.4-fpm=active"));
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertSame('2 running: nginx, php8.4-fpm', $ok->message, 'which ones, e.g. the database');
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

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("APP_ENV=production\nAPP_DEBUG=false\nLOG_LEVEL=warning"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("APP_ENV=production\nAPP_DEBUG=true\nLOG_LEVEL=warning"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("APP_ENV=local\nAPP_DEBUG=false"))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('NO-ENV=/var/www/app/.env'))->status);
        // No app folder: said, not skipped.
        $none = new Server('none', '203.0.113.9', 'root');
        $this->assertNull($check->command($none));
        $this->assertSame(Status::Warn, $check->evaluate($none, null)->status);
        $this->assertSame(Status::Warn, (new HttpOk)->evaluate($none, null)->status);
    }

    public function test_a_port_that_is_blocked_outside_the_server_is_said_plainly(): void
    {
        $server = $this->server(['url' => 'https://example.com:4430']);
        $says = function (string $error) use ($server) {
            Http::fake(fn () => throw new ConnectionException($error));

            return (new HttpOk)->evaluate($server, null);
        };
        $blocked = $says('cURL error 28: Connection timed out after 10002 milliseconds (see https://curl.se)');
        $this->assertSame([Status::Fail, "https://example.com:4430/up can't be reached: port 4430 doesn't answer"], [$blocked->status, $blocked->message]);
        $this->assertStringContainsString('open TCP 4430 at your hosting company', (string) $blocked->hint);
        $this->assertStringContainsString('--check=firewall', (string) $blocked->hint);
    }

    public function test_a_slow_site_is_not_called_blocked(): void
    {
        $this->assertFalse(SiteCheck::unreachable('cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received'));
        $this->assertTrue(SiteCheck::unreachable('cURL error 28: Failed to connect to example.com port 4430 after 10002 ms: Timeout was reached'));
        $this->assertStringContainsString('open TCP 4430', SiteCheck::fetchError('cURL error 28: Connection timed out after 15001 milliseconds', 'https://example.com:4430')[1]);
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
        $server = $this->server(['type' => 'pi-python', 'path' => '/home/pi/app'], ['python.version' => '3.11']);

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
        $this->assertStringNotContainsString('.venv', $check->command(new Server('x', '203.0.113.9', 'root', app: 'python', type: 'pi-python')));
    }

    public function test_backup_age(): void
    {
        $check = new Checks\BackupAge;
        // Without spatie/laravel-backup in the project there are no backups: a failure that says what to run.
        $off = $this->server(['path' => '/var/www/site']);
        $this->assertTrue($check->applies($off));
        $this->assertFalse($check->applies($this->server(['type' => 'pi-python'])));
        $this->assertNull($check->command($off));
        $result = $check->evaluate($off, null);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('there are no backups', $result->message);
        $this->assertStringContainsString('composer server backups --server=web', $result->hint);

        // With it, the zips in the app's own storage count; the limit is 26 hours.
        $project = sys_get_temp_dir().'/server-kit-age-'.bin2hex(random_bytes(4));
        mkdir($project);
        file_put_contents("{$project}/composer.json", '{"require": {"spatie/laravel-backup": "^10.0"}}');
        config(['server-kit.project' => $project]);
        $server = $this->server(['path' => '/var/www/site']);
        $this->assertStringContainsString("d='/var/www/site'", $check->command($server));
        $this->assertStringContainsString("p=\"\$d\"/'storage/app/private'", $check->command($server));
        $this->assertStringContainsString("-name '*.zip'", $check->command($server));

        $late = time() - 27 * 3600;
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('now='.time()."\ncount=1\nnewest={$late} 5242880 /var/www/site/a.zip"))->status);
        $now = time();

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("now={$now}\ncount=3\nnewest=".($now - 3600).' 5242880 /var/www/site/2026-12-02.zip'))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("now={$now}\ncount=3\nnewest=".($now - 3 * 86400).' 5242880 /var/www/site/old.zip'))->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output("now={$now}\ncount=0"))->status);

        unlink("{$project}/composer.json");
        rmdir($project);
    }

    public function test_caddy(): void
    {
        $check = new Checks\Caddy;
        $site = $this->server(['url' => 'https://example.com']);
        $now = time();
        $days = fn (int $d) => $now + $d * 86400 + 3600;
        $out = fn (string $lines) => new Output("state=active\nrestart=on-failure\nnow={$now}\n{$lines}");

        $this->assertTrue($check->applies($site));
        $this->assertFalse($check->applies($this->server(['type' => 'pi-python'])));
        $this->assertStringContainsString("'www.example.com'", $check->command($site));
        $this->assertStringContainsString('/certificate obtained successfully/ { buf = ""; next }', $check->command($site), 'only failures after the last success count');

        $this->assertSame(Status::Fail, $check->evaluate($site, new Output('installed=no'))->status);
        $this->assertSame(Status::Fail, $check->evaluate($site, new Output("state=failed\nrestart=on-failure"))->status);

        $ok = $check->evaluate($site, $out("site_example.com=yes\nexpires_example.com={$days(80)}\nerrors_example.com=0\nsite_www.example.com=no"));
        $this->assertSame(Status::Ok, $ok->status, 'no www. in the Caddyfile: not its DNS yet, nothing to check');
        $this->assertSame('running, example.com: 80 days left, renews itself', $ok->message);

        $both = $check->evaluate($site, $out("site_example.com=yes\nexpires_example.com={$days(80)}\nerrors_example.com=0\nsite_www.example.com=yes\nexpires_www.example.com={$days(70)}\nerrors_www.example.com=0"));
        $this->assertSame('running, example.com: 80 days left, www.example.com: 70 days left, renew themselves', $both->message);

        $www = $check->evaluate($site, $out("site_example.com=yes\nexpires_example.com={$days(80)}\nerrors_example.com=0\nsite_www.example.com=yes\nexpires_www.example.com=0\nerrors_www.example.com=2\nlast_error_www.example.com=connection refused"));
        $this->assertSame(Status::Warn, $www->status);
        $this->assertStringContainsString('no certificate for www.example.com yet. 2 failed attempts', $www->message);

        $noLog = $check->evaluate($site, $out("access_log=0\nsite_example.com=yes\nexpires_example.com={$days(80)}\nerrors_example.com=0"));
        $this->assertSame(Status::Warn, $noLog->status);
        $this->assertSame('no access log, so there are no visitor numbers (composer server stats)', $noLog->message);
        $this->assertSame(Status::Ok, $check->evaluate($site, $out("access_log=1\nsite_example.com=yes\nexpires_example.com={$days(80)}\nerrors_example.com=0"))->status);

        $renewing = $check->evaluate($site, $out("site_example.com=yes\nexpires_example.com={$days(50)}\nerrors_example.com=3\nlast_error_example.com=timeout"));
        $this->assertSame(Status::Warn, $renewing->status, 'renewals failing shows long before the days run low');
        $this->assertStringContainsString('timeout', $renewing->message);

        $this->assertSame(Status::Fail, $check->evaluate($site, $out("site_example.com=yes\nexpires_example.com={$days(5)}\nerrors_example.com=0"))->status);
        $this->assertSame(Status::Warn, $check->evaluate($site, $out('site_example.com=no'))->status, "Caddyfile doesn't serve the domain");
        $this->assertSame(Status::Warn, $check->evaluate($site, new Output("state=active\nrestart=no\nnow={$now}\nsite_example.com=yes\nexpires_example.com={$days(80)}"))->status, 'not restarted if it stops');

        $this->assertSame(Status::Ok, $check->evaluate($this->server(), $out(''))->status, 'no domain yet');
        $this->assertSame(['app.example.com'], array_values(array_filter(
            [Provision::siteHost($this->server(['url' => 'https://app.example.com'])), Provision::alias('app.example.com')]
        )), 'subdomains get no www.');
    }

    public function test_dns(): void
    {
        $check = new Checks\Dns;
        $site = $this->server(['url' => 'https://example.com']);

        $this->assertTrue($check->applies($site));
        $this->assertFalse($check->applies($this->server()));

        Dns::$resolver = fn () => ['203.0.113.9'];
        $ok = $check->evaluate($site, null);
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertSame('example.com → 203.0.113.9, www.example.com → 203.0.113.9', $ok->message);

        Dns::$resolver = fn (string $name) => $name === 'example.com' ? ['198.51.100.4'] : [];
        $moved = $check->evaluate($site, null);
        $this->assertSame(Status::Fail, $moved->status, 'a rebuilt server at a new address, A record not updated');
        $this->assertStringContainsString('composer server deploy --server=web', (string) $moved->hint);

        Dns::$resolver = fn (string $name) => $name === 'example.com' ? ['203.0.113.9'] : ['198.51.100.4'];
        $this->assertSame(Status::Fail, $check->evaluate($site, null)->status, 'www. points elsewhere');

        Dns::$resolver = fn () => null;
        $this->assertSame(Status::Skip, $check->evaluate($site, null)->status, "couldn't look it up");
    }

    public function test_app_env_production_settings(): void
    {
        $check = new Checks\AppEnvironment;
        $server = $this->server(['path' => '/var/www/app', 'url' => 'https://example.com'], config: ['app.env' => ['LOG_LEVEL' => 'warning', 'bad key' => 'x']]);
        $good = "APP_ENV=production\nAPP_DEBUG=false\nAPP_URL=https://example.com\nSESSION_SECURE_COOKIE=true\nLOG_LEVEL=warning\nKEY_LENGTH=51\nDB_PASSWORD_SET=0\nMODE=640";
        $with = fn (string $lines) => $check->evaluate($server, new Output($good."\n".$lines));

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output($good))->status, 'SQLite needs no password');
        $this->assertSame(['LOG_LEVEL' => 'warning'], Checks\AppEnvironment::required($server), 'bad key names are left out');
        $this->assertStringContainsString('LOG_LEVEL', (string) $check->command($server));

        $debug = $check->evaluate($server, new Output(str_replace('LOG_LEVEL=warning', 'LOG_LEVEL=debug', $good)));
        $this->assertSame(Status::Fail, $debug->status);
        $this->assertStringContainsString("LOG_LEVEL is 'debug' (expected 'warning')", $debug->message);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output(str_replace("LOG_LEVEL=warning\n", '', $good)))->status, 'missing');

        $this->assertSame(Status::Fail, $with('DEBUGBAR_ENABLED=true')->status);
        $this->assertSame(Status::Fail, $check->evaluate($server, new Output(str_replace('KEY_LENGTH=51', 'KEY_LENGTH=0', $good)))->status, 'no APP_KEY');
        $this->assertSame(Status::Warn, $check->evaluate($server, new Output(str_replace('https://example.com', 'http://localhost', $good)))->status, 'APP_URL');
        $this->assertSame(Status::Warn, $check->evaluate($server, new Output(str_replace('SESSION_SECURE_COOKIE=true', 'SESSION_SECURE_COOKIE=false', $good)))->status);
        $this->assertSame(Status::Warn, $with('DB_CONNECTION=mysql')->status, 'MySQL without a password');
        $this->assertSame(Status::Ok, $with("DB_CONNECTION=mysql\nDB_PASSWORD_SET=1")->status);
        $stale = $with('STALE_CACHE=yes');
        $this->assertSame(Status::Warn, $stale->status);
        $this->assertStringContainsString('composer server cache --server=web', (string) $stale->hint);
    }

    public function test_app_env_file_is_not_readable_by_everyone(): void
    {
        $check = new Checks\AppEnvironment;
        $server = $this->server(['path' => '/var/www/app']);

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("APP_ENV=production\nAPP_DEBUG=false\nLOG_LEVEL=warning\nMODE=640"))->status);
        $open = $check->evaluate($server, new Output("APP_ENV=production\nAPP_DEBUG=false\nMODE=644"));
        $this->assertSame(Status::Fail, $open->status);
        $this->assertStringContainsString('chmod 640', (string) $open->hint);
    }

    public function test_a_check_server_kit_no_longer_has_warns_instead_of_stopping_health(): void
    {
        $server = $this->server([], ['check_lists.laravel' => [Checks\Fail2ban::class, 'PaulBonnette\\ServerKit\\Health\\Checks\\Coturn']]);
        $checks = $this->app->make(HealthRunner::class)->checksFor($server);

        $this->assertSame(['fail2ban', 'coturn'], array_map(fn ($c) => $c->name(), $checks));
        $result = $checks[1]->evaluate($server, null);
        $this->assertSame(Status::Warn, $result->status);
        $this->assertSame('no such check in this server-kit: remove Coturn::class from config/server-kit.php', $result->message);
        $this->assertSame('composer server config --compare', $result->hint);
        $this->assertSame('app-environment', (new Checks\Missing('X\\AppEnvironment'))->name());
    }
}
