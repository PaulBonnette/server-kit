<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\OffsiteAge;
use PaulBonnette\ServerKit\Health\Checks\RestoreTest;
use PaulBonnette\ServerKit\Health\Fixes;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Offsite;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;
use ZipArchive;

class OffsiteTest extends TestCase
{
    private const NOW = 1_800_000_000;

    protected function server(array $entry = [], array $config = []): \PaulBonnette\ServerKit\Servers\Server
    {
        return $this->offsiteServer($entry, $config);
    }

    private function offsiteServer(array $entry = [], array $config = []): \PaulBonnette\ServerKit\Servers\Server
    {
        return parent::server($entry + ['path' => '/var/www/site'], $config + ['backups' => ['path' => 'storage/app/private', 'files' => '*.zip']]);
    }

    private function listing(int $ago, int $size = 2_000_000): string
    {
        $time = gmdate('Y-m-d\TH:i:s\Z', self::NOW - $ago);

        return json_encode([['Path' => 'App/2026-12-17-03-00-00.zip', 'Size' => $size, 'ModTime' => $time]]);
    }

    private function offsite(string $text, array $config = []): \PaulBonnette\ServerKit\Health\Result
    {
        return (new OffsiteAge)->evaluate($this->server(config: $config), new Output($text));
    }

    public function test_no_offsite_copy_fails_and_fix_sets_it_up(): void
    {
        $result = $this->offsite('now='.self::NOW."\nstate=none");
        $this->assertSame(Status::Fail, $result->status);
        $this->assertSame(['backups'], Fixes::of('offsite', $result));
    }

    public function test_the_hosts_own_backups_can_stand_in_but_only_as_a_warning(): void
    {
        $result = $this->offsite('state=none', ['offsite' => 'host']);
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('host', $result->message);
    }

    public function test_a_fresh_copy_passes_and_an_old_or_empty_or_unreachable_one_fails(): void
    {
        $set = fn (string $json, string $timer = 'active') => "now=".self::NOW."\nstate=set\ntimer={$timer}\nlast=success\njson={$json}";

        $this->assertSame(Status::Ok, $this->offsite($set($this->listing(3 * 3600)))->status);
        $this->assertSame(Status::Fail, $this->offsite($set($this->listing(30 * 3600)))->status);
        $this->assertSame(Status::Fail, $this->offsite($set($this->listing(60, 0)))->status);
        $this->assertSame(Status::Fail, $this->offsite($set('[]'))->status);
        $this->assertSame(Status::Fail, $this->offsite($set($this->listing(60), 'inactive'))->status);

        $down = $this->offsite($set('Failed to create file system: sftp: connection refused'));
        $this->assertSame(Status::Fail, $down->status);
        $this->assertStringContainsString('connection refused', $down->message);
    }

    public function test_the_newest_of_several_copies_counts(): void
    {
        $files = json_encode([
            ['Path' => 'old.zip', 'Size' => 5, 'ModTime' => gmdate('Y-m-d\TH:i:s\Z', self::NOW - 9 * 86400)],
            ['Path' => 'new.zip', 'Size' => 5, 'ModTime' => gmdate('Y-m-d\TH:i:s\Z', self::NOW - 600)],
        ]);

        $this->assertSame(Status::Ok, $this->offsite("now=".self::NOW."\nstate=set\ntimer=active\njson={$files}")->status);
    }

    public function test_without_local_backups_there_is_nothing_to_copy(): void
    {
        $server = parent::server([], ['backups' => false]);
        $this->assertSame(Status::Skip, (new OffsiteAge)->evaluate($server, new Output('state=none'))->status);
    }

    public function test_a_restore_must_have_been_tested_lately_and_have_worked(): void
    {
        $check = fn (string $text, array $config = []) => (new RestoreTest)->evaluate($this->server(config: $config), new Output($text));
        $now = 'now='.self::NOW;

        $never = $check("{$now}\nnever=1");
        $this->assertSame(Status::Warn, $never->status);
        $this->assertSame(['restore-test'], Fixes::of('restore-test', $never->withHint((new RestoreTest)->advice($this->server()))));

        $ok = $check("{$now}\nts=".(self::NOW - 5 * 86400)."\nresult=ok\nwhere=offsite\ndetail=restored: 12 tables, 40 rows");
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertStringContainsString('12 tables', $ok->message);

        $old = $check("{$now}\nts=".(self::NOW - 31 * 86400)."\nresult=ok\nwhere=offsite\ndetail=fine");
        $this->assertSame(Status::Warn, $old->status);

        $bad = $check("{$now}\nts=".(self::NOW - 86400)."\nresult=failed\nwhere=offsite\ndetail=the zip is damaged");
        $this->assertSame(Status::Fail, $bad->status);
        $this->assertStringContainsString('damaged', $bad->message);
    }

    public function test_the_restore_interval_defaults_to_30_days_and_zero_turns_it_off(): void
    {
        $this->assertSame(30, Offsite::restoreDays($this->server()));
        $this->assertTrue((new RestoreTest)->applies($this->server()));

        $this->assertSame(7, Offsite::restoreDays($this->server(config: ['restore_test_days' => 7])));
        $this->assertFalse((new RestoreTest)->applies($this->server(config: ['restore_test_days' => 0])));
    }

    public function test_env_sets_the_restore_interval(): void
    {
        putenv('SERVER_KIT_RESTORE_TEST_DAYS=14');
        $config = require __DIR__.'/../../config/server-kit.php';
        putenv('SERVER_KIT_RESTORE_TEST_DAYS');

        $this->assertSame(14, $config['restore_test_days']);
    }

    public function test_sftp_and_s3_settings(): void
    {
        $server = $this->server();
        $sftp = Offsite::settings($server, 'sftp', ['host' => 'box.example.com', 'user' => 'u1', 'port' => '23', 'path' => '/backups/web/'], '*.zip');
        $this->assertSame('sftp', $sftp['RCLONE_CONFIG_OFFSITE_TYPE']);
        $this->assertSame('backups/web', $sftp['OFFSITE_PATH']);
        $this->assertSame('/etc/server-kit/offsite-web.key', $sftp['RCLONE_CONFIG_OFFSITE_KEY_FILE']);
        $this->assertArrayHasKey('RCLONE_CONFIG_OFFSITE_KNOWN_HOSTS_FILE', $sftp);

        $spaces = Offsite::settings($server, 's3', ['endpoint' => 'nyc3.digitaloceanspaces.com', 'region' => 'nyc3', 'access_key' => 'A', 'secret_key' => 'S', 'path' => 'bucket/web'], '*.zip');
        $this->assertSame('DigitalOcean', $spaces['RCLONE_CONFIG_OFFSITE_PROVIDER']);
        $aws = Offsite::settings($server, 's3', ['endpoint' => '', 'region' => 'us-east-1', 'access_key' => 'A', 'secret_key' => 'S', 'path' => 'bucket'], '*');
        $this->assertSame('AWS', $aws['RCLONE_CONFIG_OFFSITE_PROVIDER']);

        $this->assertStringContainsString("OFFSITE_PATH='backups/web'\n", Offsite::envText($sftp));
        $this->assertNotNull(Offsite::valueProblem("pa'ss"));
        $this->assertNull(Offsite::valueProblem('pa$s w0rd/+='));
    }

    public function test_the_scripts_are_valid_shell(): void
    {
        $server = $this->server();
        $scripts = [
            'runner' => Offsite::runner($server),
            'install sftp' => Offsite::install($server, Offsite::envText(['A' => 'b']), ['host' => 'box.example.com', 'port' => '22']),
            'install keep' => Offsite::install($server, null, null),
            'restore offsite' => Offsite::restoreTest($server, true),
            'restore local' => Offsite::restoreTest($server, false),
        ];
        foreach ($scripts as $name => $script) {
            $check = new Process(['bash', '-n'], null, null, $script);
            $check->run();
            $this->assertTrue($check->isSuccessful(), "{$name}: ".$check->getErrorOutput());
        }
        $this->assertStringContainsString('OnCalendar=*-*-* 04:00:00', Offsite::units($server)['timer']);
        $this->assertStringContainsString('User=deploy', Offsite::units($server)['service']);
    }

    private function verify(string $file, bool $full = false): array
    {
        $process = new Process(['bash', '-c', 'f='.escapeshellarg($file)."\n".Offsite::verify($full)]);
        $process->run();

        return (new Output($process->getOutput()))->pairs();
    }

    private function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kit').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    public function test_a_raw_sqlite_backup_is_opened_not_just_found(): void
    {
        if (trim((string) shell_exec('command -v python3')) === '') {
            $this->markTestSkipped('python3 is not installed');
        }
        $good = tempnam(sys_get_temp_dir(), 'kit').'.sqlite';
        shell_exec('python3 -c '.escapeshellarg('import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); c.execute("create table users(id integer)"); c.commit()').' '.escapeshellarg($good));
        $this->assertSame('ok', $this->verify($good)['result']);
        $this->assertMatchesRegularExpression('/1 tables?/', $this->verify($good)['detail']);

        $empty = tempnam(sys_get_temp_dir(), 'kit').'.sqlite';
        shell_exec('python3 -c '.escapeshellarg('import sqlite3,sys; sqlite3.connect(sys.argv[1]).execute("pragma user_version=1")').' '.escapeshellarg($empty));
        file_put_contents($empty, str_repeat('x', 4096));
        $this->assertSame('failed', $this->verify($empty)['result']);
    }

    public function test_the_restore_check_reads_a_real_backup(): void
    {
        if (trim((string) shell_exec('command -v unzip')) === '') {
            $this->markTestSkipped('unzip is not installed');
        }
        $dump = "CREATE TABLE users (id integer primary key, name text);\nINSERT INTO users VALUES (1,'a');\nINSERT INTO users VALUES (2,'b');\n";

        $good = $this->verify($this->zip(['db-dumps/sqlite-site.sql' => $dump, 'readme.txt' => 'x']));
        $this->assertSame('ok', $good['result'], $good['detail'] ?? '');
        $this->assertMatchesRegularExpression('/1 tables?/', $good['detail']);
        if (trim((string) shell_exec('command -v sqlite3')) !== '') {
            $this->assertStringContainsString('2 rows', $good['detail']);
        }

        $mysql = $this->verify($this->zip(['db-dumps/mysql-site.sql' => $dump]));
        $this->assertSame('ok', $mysql['result']);

        $noTables = $this->verify($this->zip(['db-dumps/sqlite-site.sql' => '-- nothing']));
        $this->assertSame('failed', $noTables['result']);

        $files = $this->verify($this->zip(['a.txt' => 'a']));
        $this->assertSame('ok', $files['result']);
        $this->assertStringContainsString('no database dump', $files['detail']);

        // Our own backup must hold the database and .env too.
        $this->assertSame('ok', $this->verify($this->zip(['db-dumps/sqlite-site.sql' => $dump, 'var/www/site/.env' => 'APP_KEY=x']), true)['result']);
        $noEnv = $this->verify($this->zip(['db-dumps/sqlite-site.sql' => $dump, 'var/www/site/app.php' => 'x']), true);
        $this->assertSame('failed', $noEnv['result']);
        $this->assertStringContainsString('.env', $noEnv['detail']);
        $this->assertSame('failed', $this->verify($this->zip(['var/www/site/.env' => 'x']), true)['result']);

        $broken = tempnam(sys_get_temp_dir(), 'kit').'.zip';
        file_put_contents($broken, 'this is not a zip');
        $this->assertSame('failed', $this->verify($broken)['result']);

        $empty = tempnam(sys_get_temp_dir(), 'kit').'.zip';
        $this->assertSame('failed', $this->verify($empty)['result']);
    }
}
