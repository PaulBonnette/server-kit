<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Health\Checks\VaultClients;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\Vault;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;
use ZipArchive;

class VaultTest extends TestCase
{
    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIabcdefgh server-kit backups';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/server-kit-vault-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents("{$this->dir}/vault.conf", json_encode(['name' => 'vault', 'ntfy' => ['topic' => 'topic1']]));
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
        parent::tearDown();
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            @chmod($path, 0700);
            foreach (scandir($path) as $entry) {
                $entry === '.' || $entry === '..' || $this->remove("{$path}/{$entry}");
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @chmod($path, 0600);
            @unlink($path);
        }
    }

    /** Run the vault script on the temporary folder. @return array{0: int, 1: string} */
    private function vault(array $args, array $env = []): array
    {
        $process = new Process(['python3', __DIR__.'/../../resources/vault.py', ...$args], null, $env + [
            'VAULT_ROOT' => "{$this->dir}/root", 'VAULT_CONF' => "{$this->dir}/vault.conf", 'VAULT_NO_USERS' => '1',
            'VAULT_STABLE_SECONDS' => '0', 'VAULT_LOGIN_ALERT_CONF' => '/nonexistent',
        ]);
        $process->run();

        return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
    }

    private function ledger(?string $source = null, array $env = []): array
    {
        [, $out] = $this->vault(array_filter(['status', $source]), $env);

        return json_decode($out, true);
    }

    private function zip(array $files, string $name = 'App/2026-12-17-03-00-00.zip', string $source = 'website'): void
    {
        $path = "{$this->dir}/root/clients/bk-{$source}/upload/{$name}";
        @mkdir(dirname($path), 0777, true);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($files as $inside => $content) {
            $zip->addFromString($inside, $content);
        }
        $zip->close();
    }

    private function backup(?string $dump = null): array
    {
        return ['db-dumps/sqlite-site.sql' => $dump ?? "CREATE TABLE users (id integer primary key, name text);\nINSERT INTO users VALUES (1,'a');\nINSERT INTO users VALUES (2,'b');\n", 'var/www/site/.env' => 'APP_KEY=x'];
    }

    private function letIn(string $source = 'website'): void
    {
        [$code, $out] = $this->vault(['add-client', $source, self::KEY, '--from', '203.0.113.9']);
        $this->assertSame(0, $code, $out);
    }

    public function test_a_source_is_let_in_with_a_key_that_can_only_come_from_its_address(): void
    {
        $this->letIn();

        $keys = (string) file_get_contents("{$this->dir}/root/keys/bk-website");
        $this->assertStringStartsWith('restrict,from="203.0.113.9" ssh-ed25519 ', $keys);
        $this->assertDirectoryExists("{$this->dir}/root/clients/bk-website/upload");
        $this->assertSame('website', array_key_first($this->ledger()['sources']));

        [$code, $out] = $this->vault(['add-client', 'Bad Name', self::KEY]);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('not a name for a source', $out);
        [$code, $out] = $this->vault(['add-client', 'web', 'ssh-ed25519']);
        $this->assertStringContainsString('not a public SSH key', $out);
        [, $out] = $this->vault(['add-client', 'web', "ssh-ed25519 AAAA\nrestrict,command=x"]);
        $this->assertStringContainsString('not a public SSH key', $out, 'one line, nothing smuggled in');

        $this->vault(['remove-client', 'website']);
        $this->assertSame('', (string) file_get_contents("{$this->dir}/root/keys/bk-website"));
        $this->assertFalse($this->ledger()['sources']['website']['enabled']);
    }

    public function test_an_upload_is_checked_then_sealed_where_the_source_cannot_reach_it(): void
    {
        $this->letIn();
        $this->zip($this->backup());
        file_put_contents("{$this->dir}/root/clients/bk-website/upload/App/broken.zip", 'not a zip');
        file_put_contents("{$this->dir}/root/clients/bk-website/upload/App/empty.zip", '');

        [$code, $out] = $this->vault(['ingest']);

        $this->assertSame(0, $code, $out);
        $stored = glob("{$this->dir}/root/store/website/*");
        $this->assertCount(1, $stored);
        $this->assertMatchesRegularExpression('/^\d{8}T\d{6}Z__App__2026-12-17-03-00-00\.zip$/', basename($stored[0]));
        $this->assertSame(0400, fileperms($stored[0]) & 0777);
        $this->assertSame([], glob("{$this->dir}/root/clients/bk-website/upload/*"), 'the upload folder is emptied, folders too');
        $this->assertCount(2, glob("{$this->dir}/root/rejected/website/*"));
        $this->assertStringContainsString('not a zip file', $out);

        $s = $this->ledger('website')['sources']['website'];
        $this->assertSame(1, $s['files']);
        $this->assertTrue($s['newest']['verified']);
        $this->assertSame(64, strlen($s['newest']['sha256']));
        $this->assertCount(2, $s['rejected']);
    }

    public function test_an_upload_still_being_written_is_left_alone_and_a_full_quota_refuses(): void
    {
        $this->letIn();
        $this->zip($this->backup());

        $this->vault(['ingest'], ['VAULT_STABLE_SECONDS' => '3600']);
        $this->assertSame([], glob("{$this->dir}/root/store/website/*"), 'too new to touch');
        $this->assertCount(1, glob("{$this->dir}/root/clients/bk-website/upload/App/*"));
        unlink(glob("{$this->dir}/root/clients/bk-website/upload/App/*")[0]);

        // 1 MB each: the second one doesn't fit.
        $this->zip(['db-dumps/sqlite-site.sql' => base64_encode(random_bytes(900_000)), 'var/.env' => 'x']);
        file_put_contents("{$this->dir}/vault.conf", json_encode(['quota_mb' => 1]));
        $this->vault(['ingest']);
        $this->assertCount(1, glob("{$this->dir}/root/store/website/*"));
        $this->zip(['db-dumps/sqlite-site.sql' => base64_encode(random_bytes(900_000)), 'var/.env' => 'x'], 'App/second.zip');
        [, $out] = $this->vault(['ingest']);
        $this->assertStringContainsString('over the quota', $out);
        $this->assertCount(1, glob("{$this->dir}/root/store/website/*"), 'only the first is kept');
    }

    public function test_rotation_keeps_days_weeks_months_and_years_and_never_the_newest(): void
    {
        $this->letIn();
        $store = "{$this->dir}/root/store/website";
        // One backup a day for six years, ending on 2026-12-17.
        $end = new \DateTimeImmutable('2026-12-17 03:00:00', new \DateTimeZone('UTC'));
        for ($i = 0; $i < 2200; $i++) {
            file_put_contents($store.'/'.$end->modify("-{$i} days")->format('Ymd\THis\Z').'__App__x.zip', 'x');
        }

        [$code, $out] = $this->vault(['rotate'], ['VAULT_NOW' => (string) $end->modify('+1 hour')->getTimestamp()]);
        $this->assertSame(0, $code, $out);

        $names = array_map('basename', glob("{$store}/*"));
        $kept = $this->ledger('website', ['VAULT_NOW' => (string) $end->getTimestamp()])['sources']['website']['kept'];
        $this->assertContains('20261217T030000Z__App__x.zip', $names, 'the newest stays');
        $this->assertLessThanOrEqual(7 + 4 + 12 + 5, count($names));
        $this->assertGreaterThanOrEqual(7 + 3 + 11, count($names));
        $this->assertEquals(['daily' => 7, 'weekly' => 4, 'monthly' => 12, 'yearly' => 5], $kept);
        // The last 7 days are all there; a day 20 days ago is not (its week's newest, if anything, is).
        for ($i = 0; $i < 7; $i++) {
            $this->assertContains($end->modify("-{$i} days")->format('Ymd\THis\Z').'__App__x.zip', $names);
        }
        $this->assertNotContains($end->modify('-20 days')->format('Ymd\THis\Z').'__App__x.zip', $names);
    }

    public function test_a_gap_does_not_cost_old_backups_and_the_last_one_is_never_removed(): void
    {
        $this->letIn();
        $store = "{$this->dir}/root/store/website";
        // Only three backups, months apart: all are the newest of their day, week, month.
        foreach (['20260101T030000Z', '20260401T030000Z', '20260901T030000Z'] as $stamp) {
            file_put_contents("{$store}/{$stamp}__a.zip", 'x');
        }
        file_put_contents("{$this->dir}/vault.conf", json_encode(['retention' => ['daily' => 1, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0]]));

        [, $out] = $this->vault(['rotate', '--dry-run']);
        $this->assertStringContainsString('would delete website/20260101T030000Z__a.zip', $out);
        $this->assertCount(3, glob("{$store}/*"), 'a dry run deletes nothing');

        $this->vault(['rotate']);
        $this->assertSame(['20260901T030000Z__a.zip'], array_map('basename', glob("{$store}/*")), 'daily=1 keeps the newest day only; the newest is never lost');
    }

    public function test_a_source_gone_quiet_is_a_phone_message_once_and_again_when_it_is_back(): void
    {
        $this->letIn();
        $this->zip($this->backup());
        $this->vault(['ingest']);
        $soon = (string) (time() + 3600);
        $late = (string) (time() + 40 * 3600);

        [, $fresh] = $this->vault(['alert', '--dry-run'], ['VAULT_NOW' => $soon]);
        $this->assertSame('', trim($fresh), 'a recent backup is quiet');

        [, $quiet] = $this->vault(['alert', '--dry-run'], ['VAULT_NOW' => $late]);
        $this->assertStringContainsString('vault: no backup from website for 4', $quiet);
        $this->assertStringContainsString('Check website', $quiet);
    }

    public function test_a_source_that_never_sent_a_backup_is_said_only_after_the_limit(): void
    {
        $this->letIn();

        [, $new] = $this->vault(['alert', '--dry-run'], ['VAULT_NOW' => (string) (time() + 3600)]);
        $this->assertSame('', trim($new));
        [, $old] = $this->vault(['alert', '--dry-run'], ['VAULT_NOW' => (string) (time() + 30 * 3600)]);
        $this->assertStringContainsString('has never sent a backup', $old);
    }

    public function test_the_restore_check_loads_a_sqlite_dump_and_refuses_what_is_wrong(): void
    {
        $this->letIn();
        $this->zip($this->backup());
        $this->vault(['ingest']);
        [, $out] = $this->vault(['restore', 'website']);
        $this->assertStringContainsString('website: ok: restored into a new SQLite database: 1 tables, 2 rows', $out);
        $this->assertSame('ok', $this->ledger('website')['sources']['website']['restore']['result']);

        // A dump from a source that was taken over may try to reach outside its own database.
        $evil = "{$this->dir}/evil.db";
        $this->zip($this->backup("CREATE TABLE t (id integer);\nATTACH DATABASE '{$evil}' AS x;\nCREATE TABLE x.y (a);\n"), 'App/2.zip');
        sleep(1);
        $this->vault(['ingest']);
        [, $out] = $this->vault(['restore', 'website']);
        $this->assertStringContainsString('website: failed', $out);
        $this->assertFileDoesNotExist($evil);

        $this->zip(['db-dumps/sqlite-site.sql' => "CREATE TABLE t (id integer);\n"], 'App/3.zip');
        sleep(1);
        $this->vault(['ingest']);
        [, $out] = $this->vault(['restore', 'website']);
        $this->assertStringContainsString("not .env", $out);

        $this->zip(['a.txt' => 'a', 'var/.env' => 'x'], 'App/4.zip');
        sleep(1);
        $this->vault(['ingest']);
        [, $out] = $this->vault(['restore', 'website']);
        $this->assertStringContainsString('no database dump', $out);
    }

    public function test_other_databases_are_read_for_now_and_said_so(): void
    {
        $this->letIn();
        $this->zip(['db-dumps/pgsql-site.sql' => "CREATE TABLE users (id int);\nCREATE TABLE posts (id int);\n", 'var/.env' => 'x']);
        $this->vault(['ingest']);

        [, $out] = $this->vault(['restore', 'website']);
        $this->assertStringContainsString('website: partial: the pgsql dump lists 2 tables', $out);
    }

    public function test_the_restore_runs_when_due_not_every_night(): void
    {
        $this->letIn();
        $this->zip($this->backup());
        $this->vault(['ingest']);

        [, $first] = $this->vault(['restore', '--due']);
        [, $again] = $this->vault(['restore', '--due']);

        $this->assertStringContainsString('website: ok', $first);
        $this->assertSame('', trim($again));
    }

    private function vaultServer(array $config = []): \PaulBonnette\ServerKit\Servers\Server
    {
        return parent::server(['type' => 'sftp-backup'], $config);
    }

    public function test_the_vault_type_opens_sftp_to_its_sources_only(): void
    {
        $base = require __DIR__.'/../../config/server-kit.php';
        $base['servers'] = [
            'vault' => ['host' => '198.51.100.7', 'user' => 'admin', 'type' => 'sftp-backup'],
            'web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'type' => 'laravel-caddy', 'backup_to' => 'vault'],
            'shop' => ['host' => '203.0.113.10', 'user' => 'deploy', 'type' => 'laravel-caddy', 'backup_to' => 'vault'],
            'blog' => ['host' => '203.0.113.11', 'user' => 'deploy', 'type' => 'laravel-caddy'],
        ];
        $base['firewall']['sources']['admin'] = ['198.51.100.200'];
        $vault = (new ServerRepository($base))->find('vault');

        $this->assertSame('vault', $vault->app);
        $this->assertNull($vault->path);
        $rules = collect((array) $vault->setting('firewall.rules'))->mapWithKeys(fn ($r) => [$r['comment'] => $r]);
        $this->assertSame('22', (string) $rules['ssh']['port']);
        $this->assertSame(['198.51.100.200'], $rules['ssh']['from'] === ['admin'] ? $vault->setting('firewall.sources.admin') : $rules['ssh']['from']);
        $this->assertSame('2222', (string) $rules['vault']['port']);
        $this->assertSame(['backup-sources'], $rules['vault']['from']);
        $this->assertEqualsCanonicalizing(['203.0.113.9', '203.0.113.10'], $vault->setting('firewall.sources.backup-sources'));
        $this->assertEqualsCanonicalizing(['web', 'shop'], $vault->setting('vault.sources'));
    }

    public function test_a_backup_to_that_names_no_vault_is_said(): void
    {
        $base = require __DIR__.'/../../config/server-kit.php';
        $base['servers'] = ['web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'backup_to' => 'vualt']];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("BACKUP_TO=vualt");
        (new ServerRepository($base))->all();
    }

    public function test_the_sshd_settings_lock_the_sources_in(): void
    {
        $sshd = Vault::sshd();

        $this->assertStringContainsString("Match LocalPort 22\n    DenyGroups backupclients", $sshd);
        $this->assertStringContainsString('ChrootDirectory /srv/vault/clients/%u', $sshd);
        $this->assertStringContainsString('ForceCommand internal-sftp -P remove,rmdir,rename,posix-rename,symlink,link -d /upload', $sshd);
        $this->assertStringContainsString('AuthorizedKeysFile /srv/vault/keys/%u', $sshd);
        $this->assertStringContainsString('PermitTTY no', $sshd);
        $this->assertStringEndsWith("Match All\n", $sshd, 'what is below in sshd_config is not caught by the Match blocks');
    }

    public function test_setup_installs_the_script_the_jobs_and_the_sftp_port(): void
    {
        $server = $this->vaultServer();
        $script = Vault::install($server);

        $check = new Process(['bash', '-n'], null, null, $script);
        $check->run();
        $this->assertTrue($check->isSuccessful(), $check->getErrorOutput());
        foreach (['server-kit-vault-ingest.timer', 'server-kit-vault-rotate.timer', 'server-kit-vault-alert.timer', 'server-kit-vault-restore.timer', 'ssh.socket', 'sshd -t', 'groupadd -f backupclients'] as $needle) {
            $this->assertStringContainsString($needle, $script);
        }
        $this->assertStringContainsString(base64_encode((string) file_get_contents(__DIR__.'/../../resources/vault.py')), $script);

        $units = Vault::units();
        $this->assertStringContainsString('PrivateNetwork=yes', $units['server-kit-vault-restore.service'], 'a restore runs a source\'s own SQL: no network');
        $this->assertStringContainsString('ExecStart=/usr/local/sbin/server-kit-vault restore --due', $units['server-kit-vault-restore.service']);
        $this->assertStringContainsString('OnUnitActiveSec=60s', $units['server-kit-vault-ingest.timer']);
        $this->assertCount(8, $units);

        $this->assertStringContainsString('SFTP for the servers', Vault::summary($server)[0]);
        $this->assertSame(Vault::summary($server), Provision::summary($server));
    }

    public function test_the_settings_follow_the_config(): void
    {
        $server = $this->vaultServer(['vault' => ['retention' => ['daily' => 14, 'yearly' => 10], 'quota_mb' => 100], 'notify' => ['topic' => 'abc', 'url' => 'https://ntfy.example/']]);
        $conf = json_decode(Vault::conf($server), true);

        $this->assertSame(['daily' => 14, 'weekly' => 4, 'monthly' => 12, 'yearly' => 10], $conf['retention']);
        $this->assertSame(100, $conf['quota_mb']);
        $this->assertSame(['url' => 'https://ntfy.example', 'topic' => 'abc'], $conf['ntfy']);
        $this->assertSame(30, $conf['restore_days']);
        $this->assertSame(26, $conf['max_age_hours']);
    }

    private function check(array $sources, array $extra = [], array $timers = []): \PaulBonnette\ServerKit\Health\Result
    {
        $now = 1_800_000_000;
        $text = "now={$now}\n";
        foreach (array_keys(Vault::JOBS) as $job) {
            $text .= "timer.server-kit-vault-{$job}.timer=".($timers[$job] ?? 'active')."\n";
        }
        $text .= 'status='.json_encode(['max_age_hours' => 26, 'sources' => $sources] + $extra);

        return (new VaultClients)->evaluate($this->vaultServer(), new Output($text));
    }

    private function source(array $over = []): array
    {
        $now = 1_800_000_000;

        return $over + [
            'enabled' => true, 'registered_at' => gmdate('Y-m-d\TH:i:s\Z', $now - 86400 * 20),
            'newest' => ['at' => gmdate('Y-m-d\TH:i:s\Z', $now - 3 * 3600), 'file' => 'f.zip', 'bytes' => 2_000_000, 'verified' => true],
            'files' => 9, 'bytes' => 20_000_000, 'quota_mb' => 5000,
            'restore' => ['at' => gmdate('Y-m-d\TH:i:s\Z', $now - 86400), 'result' => 'ok', 'detail' => 'restored: 4 tables'],
            'rejected' => [], 'kept' => ['daily' => 7, 'weekly' => 2, 'monthly' => 1, 'yearly' => 0],
        ];
    }

    public function test_the_vault_check_says_how_each_source_is(): void
    {
        $ok = $this->check(['website' => $this->source(), 'shop' => $this->source()]);
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertStringContainsString('website: newest 1.9 MB 3h ago', $ok->message);

        $quiet = $this->check(['website' => $this->source(['newest' => ['at' => gmdate('Y-m-d\TH:i:s\Z', 1_800_000_000 - 30 * 3600), 'file' => 'f.zip', 'bytes' => 5, 'verified' => true]])]);
        $this->assertSame(Status::Fail, $quiet->status);
        $this->assertStringContainsString('website: no backup for 30h', $quiet->message);

        $never = $this->check(['website' => $this->source(['newest' => null])]);
        $this->assertSame(Status::Fail, $never->status);
        $this->assertStringContainsString('never sent a backup', $never->message);

        $new = $this->check(['website' => $this->source(['newest' => null, 'registered_at' => gmdate('Y-m-d\TH:i:s\Z', 1_800_000_000 - 3600)])]);
        $this->assertSame(Status::Warn, $new->status);

        $bad = $this->check(['website' => $this->source(['restore' => ['at' => gmdate('Y-m-d\TH:i:s\Z', 1_799_000_000), 'result' => 'failed', 'detail' => 'the zip is damaged']])]);
        $this->assertSame(Status::Fail, $bad->status);
        $this->assertStringContainsString('does not restore: the zip is damaged', $bad->message);

        $notYet = $this->check(['website' => $this->source(['restore' => null])]);
        $this->assertSame(Status::Warn, $notYet->status);

        $full = $this->check(['website' => $this->source(['bytes' => 4800 * 1048576])]);
        $this->assertSame(Status::Warn, $full->status);
        $this->assertStringContainsString('new backups are refused when it is full', $full->message);

        $refused = $this->check(['website' => $this->source(['rejected' => [['at' => gmdate('Y-m-d\TH:i:s\Z', 1_800_000_000 - 600), 'file' => 'x', 'why' => 'not a zip file']]])]);
        $this->assertSame(Status::Warn, $refused->status);

        $locked = $this->check(['website' => $this->source(['enabled' => false])]);
        $this->assertSame(Status::Warn, $locked->status);
    }

    public function test_the_vault_check_notices_dead_timers_and_an_empty_vault(): void
    {
        $dead = $this->check(['website' => $this->source()], timers: ['rotate' => 'inactive']);
        $this->assertSame(Status::Fail, $dead->status);
        $this->assertStringContainsString('rotate', $dead->message);

        $empty = $this->check([]);
        $this->assertSame(Status::Warn, $empty->status);
        $this->assertStringContainsString('composer server vault', $empty->hint);

        $garbled = (new VaultClients)->evaluate($this->vaultServer(), new Output("now=1\ntimer.server-kit-vault-ingest.timer=active\ntimer.server-kit-vault-rotate.timer=active\ntimer.server-kit-vault-alert.timer=active\ntimer.server-kit-vault-restore.timer=active\nstatus=sudo: command not found"));
        $this->assertSame(Status::Fail, $garbled->status);
        $this->assertTrue((new VaultClients)->applies($this->vaultServer()));
        $this->assertFalse((new VaultClients)->applies($this->server()));
    }

    public function test_a_source_that_pushes_here_but_was_never_let_in_is_said(): void
    {
        $base = require __DIR__.'/../../config/server-kit.php';
        $base['servers'] = [
            'vault' => ['host' => '198.51.100.7', 'user' => 'admin', 'type' => 'sftp-backup'],
            'web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'backup_to' => 'vault'],
        ];
        $server = (new ServerRepository($base))->find('vault');
        $text = "now=1800000000\n".implode('', array_map(fn ($j) => "timer.server-kit-vault-{$j}.timer=active\n", array_keys(Vault::JOBS)))
            .'status='.json_encode(['max_age_hours' => 26, 'sources' => ['website' => $this->source()]]);

        $result = (new VaultClients)->evaluate($server, new Output($text));

        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString("web pushes here (BACKUP_TO) but isn't let in yet", $result->message);
    }

    public function test_the_platform_is_told_from_the_servers_firmware(): void
    {
        $detect = fn (string $vendor, string $product = '', string $tag = '', string $model = '') => \PaulBonnette\ServerKit\Setup\Platform::detect(compact('vendor', 'product', 'tag', 'model'));

        $this->assertSame('digitalocean', $detect('DigitalOcean', 'Droplet'));
        $this->assertSame('hetzner', $detect('Hetzner', 'vServer'));
        $this->assertSame('aws', $detect('Amazon EC2', 'm5.large'));
        $this->assertSame('gcp', $detect('Google', 'Google Compute Engine'));
        $this->assertSame('azure', $detect('Microsoft Corporation', 'Virtual Machine', '7783-7084-3265-9085-8269-3286-77'));
        $this->assertSame('own-hardware', $detect('', '', '', 'Raspberry Pi 3 Model B Rev 1.2'));
        $this->assertNull($detect('QEMU', 'Standard PC (Q35 + ICH9, 2009)'), 'a generic guest says nothing');
        $this->assertNull($detect('Microsoft Corporation', 'Virtual Machine'), 'Hyper-V without Azure\'s tag is not Azure');
    }

    private function repo(array $providers): ServerRepository
    {
        $base = require __DIR__.'/../../config/server-kit.php';
        $base['servers'] = [
            'vault' => ['host' => '198.51.100.7', 'user' => 'admin', 'type' => 'sftp-backup'] + (isset($providers['vault']) ? ['provider' => $providers['vault']] : []),
            'web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'backup_to' => 'vault'] + (isset($providers['web']) ? ['provider' => $providers['web']] : []),
            'shop' => ['host' => '203.0.113.10', 'user' => 'deploy', 'backup_to' => 'vault'] + (isset($providers['shop']) ? ['provider' => $providers['shop']] : []),
        ];

        return new ServerRepository($base);
    }

    private function platform(\PaulBonnette\ServerKit\Servers\Server $server, string $vendor = 'DigitalOcean', string $product = 'Droplet'): \PaulBonnette\ServerKit\Health\Result
    {
        return (new \PaulBonnette\ServerKit\Health\Checks\Platform)->evaluate($server, new Output("vendor={$vendor}\nproduct={$product}\ntag=\nmodel="));
    }

    public function test_a_vault_on_the_platform_of_its_sources_fails(): void
    {
        $repo = $this->repo(['vault' => 'digitalocean', 'web' => 'digitalocean', 'shop' => 'hetzner']);

        $web = $this->platform($repo->find('web'));
        $this->assertSame(Status::Fail, $web->status);
        $this->assertStringContainsString('the same platform as its vault vault', $web->message);

        $vault = $this->platform($repo->find('vault'));
        $this->assertSame(Status::Fail, $vault->status);
        $this->assertStringContainsString('web push here', $vault->message);
        $this->assertStringNotContainsString('shop', $vault->message);

        $shop = $this->platform($repo->find('shop'), 'Hetzner', 'vServer');
        $this->assertSame(Status::Ok, $shop->status);
        $this->assertStringContainsString('on hetzner, not the platform of vault', $shop->message);
    }

    public function test_the_platform_is_read_when_env_does_not_say_and_compared_when_it_does(): void
    {
        // Nothing in .env for the vault: the source can't be compared, and is told what to add.
        $repo = $this->repo(['web' => 'digitalocean']);
        $web = $this->platform($repo->find('web'));
        $this->assertSame(Status::Warn, $web->status);
        $this->assertStringContainsString("can't compare with vault", $web->message);

        // The firmware beats nothing, but not .env: a line that is wrong is said.
        $wrong = $this->platform($this->repo(['web' => 'hetzner', 'vault' => 'aws'])->find('web'));
        $this->assertSame(Status::Warn, $wrong->status);
        $this->assertStringContainsString('says hetzner, but this server is on digitalocean', $wrong->message);

        // A guest that doesn't say who made it, and no line: asked for.
        $unknown = $this->platform($this->repo([])->find('vault'), 'QEMU', 'Standard PC');
        $this->assertSame(Status::Warn, $unknown->status);
        $this->assertStringContainsString("can't tell which hosting platform", $unknown->message);
        $this->assertStringContainsString('SERVER_KIT_n_PROVIDER=NAME', $unknown->hint);
    }

    public function test_only_vaults_and_their_sources_are_asked_where_they_are(): void
    {
        $check = new \PaulBonnette\ServerKit\Health\Checks\Platform;
        $repo = $this->repo([]);

        $this->assertTrue($check->applies($repo->find('web')));
        $this->assertTrue($check->applies($repo->find('vault')));
        $this->assertFalse($check->applies($this->server()), 'a server that pushes nowhere');
    }

    public function test_a_source_is_not_let_in_to_a_vault_on_its_own_platform(): void
    {
        config(['server-kit.servers' => [
            'vault' => ['host' => '198.51.100.7', 'user' => 'admin', 'type' => 'sftp-backup', 'provider' => 'hetzner'],
            'web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'backup_to' => 'vault', 'provider' => 'Hetzner'],
        ]]);

        $this->artisan('server:vault', ['--server' => 'vault', '--add' => 'web', '--key' => '/nonexistent.pub', '--no-interaction' => true])
            ->expectsOutputToContain('both on hetzner')
            ->assertFailed();
    }

    /** --add takes "its alias in .env, or a name": a source that isn't in .env needs --from, since its address isn't known. */
    public function test_a_source_that_is_not_in_env_can_be_let_in_with_its_address(): void
    {
        config(['server-kit.servers' => ['vault' => ['host' => '198.51.100.7', 'user' => 'admin', 'type' => 'sftp-backup']]]);
        $key = sys_get_temp_dir().'/sk-vault-'.bin2hex(random_bytes(4)).'.pub';
        file_put_contents($key, 'ssh-ed25519 '.base64_encode("\0\0\0\x0bssh-ed25519\0\0\0\x20".str_repeat('k', 32)).' test');
        $add = ['--server' => 'vault', '--add' => 'elsewhere', '--key' => $key, '--no-interaction' => true];

        $this->artisan('server:vault', $add)
            ->expectsOutputToContain("elsewhere isn't a server in this .env, so the address it pushes from isn't known")
            ->assertFailed();

        // In place of ssh: a script that keeps what the server would have been sent.
        file_put_contents("{$key}.ssh", "#!/bin/sh\necho \"$*\" > {$key}.sent\ncat >> {$key}.sent\n");
        chmod("{$key}.ssh", 0700);
        $this->app->instance(\PaulBonnette\ServerKit\Ssh\Ssh::class, new \PaulBonnette\ServerKit\Ssh\Ssh([], "{$key}.ssh"));
        $this->artisan('server:vault', $add + ['--from' => '203.0.113.50'])->assertSuccessful();
        $sent = (string) file_get_contents("{$key}.sent");
        $this->assertStringContainsString("add-client 'elsewhere'", $sent);
        $this->assertStringContainsString("--from '203.0.113.50'", $sent);
        array_map('unlink', glob("{$key}*"));
    }
}
