<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\OffsiteAge;
use PaulBonnette\ServerKit\Health\Checks\RestoreTest;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Offsite;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\ServerEnv;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;
use ZipArchive;

class OffsiteTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private string $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = sys_get_temp_dir().'/server-kit-offsite-'.bin2hex(random_bytes(4));
        mkdir($this->project);
        file_put_contents("{$this->project}/composer.json", '{"require": {"spatie/laravel-backup": "^10.0"}}');
        config(['server-kit.project' => $this->project]);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->project}/composer.json");
        @rmdir($this->project);
        parent::tearDown();
    }

    protected function server(array $entry = [], array $config = []): Server
    {
        return parent::server($entry + ['path' => '/var/www/site'], $config);
    }

    private function offsite(array $answer, array $config = []): Result
    {
        return (new OffsiteAge)->evaluate($this->server(config: $config), new Output('now='.self::NOW."\noffsite=".json_encode($answer)));
    }

    private function file(int $ago, int $size = 2_000_000): array
    {
        return ['path' => 'App/2026-12-17-03-00-00.zip', 'size' => $size, 'time' => self::NOW - $ago];
    }

    public function test_no_offsite_disk_fails_and_names_the_command(): void
    {
        $result = $this->offsite(['disks' => [], 'files' => []]);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('composer server backups', (string) $result->hint);
    }

    public function test_the_hosts_own_backups_can_stand_in_but_only_as_a_warning(): void
    {
        $result = $this->offsite(['disks' => [], 'files' => []], ['offsite' => 'host']);
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('host', $result->message);
    }

    public function test_a_fresh_copy_passes_and_an_old_or_empty_or_unreachable_one_fails(): void
    {
        $with = fn (array $files, array $extra = []) => ['disks' => ['backup-s3'], 'files' => $files] + $extra;

        $ok = $this->offsite($with([$this->file(3 * 3600)]));
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertStringContainsString('backup-s3', $ok->message);
        $this->assertSame(Status::Fail, $this->offsite($with([$this->file(30 * 3600)]))->status);
        $this->assertSame(Status::Fail, $this->offsite($with([$this->file(60, 0)]))->status);
        $this->assertSame(Status::Fail, $this->offsite($with([]))->status);

        $down = $this->offsite($with([], ['error' => 'Access Denied']));
        $this->assertSame(Status::Fail, $down->status);
        $this->assertStringContainsString('Access Denied', $down->message);
        $this->assertStringContainsString('composer server backups', (string) $down->hint);
    }

    public function test_the_newest_of_several_copies_counts(): void
    {
        $old = ['path' => 'old.zip', 'size' => 5, 'time' => self::NOW - 9 * 86400];
        $new = ['path' => 'new.zip', 'size' => 5, 'time' => self::NOW - 600];

        $this->assertSame(Status::Ok, $this->offsite(['disks' => ['backup-sftp'], 'files' => [$old, $new]])->status);
    }

    public function test_an_app_that_cannot_answer_is_a_failure_with_a_way_out(): void
    {
        $result = (new OffsiteAge)->evaluate($this->server(), new Output('failed=Class "League\\Flysystem\\AwsS3V3\\PortableVisibilityConverter" not found'));
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('composer server deploy', $result->hint);
    }

    public function test_without_backups_there_is_nothing_to_copy(): void
    {
        unlink("{$this->project}/composer.json");
        file_put_contents("{$this->project}/composer.json", '{}');
        $this->assertSame(Status::Skip, (new OffsiteAge)->evaluate($this->server(), new Output('offsite={}'))->status);
        $this->assertNull((new OffsiteAge)->command($this->server()));
    }

    public function test_a_restore_must_have_been_tested_lately_and_have_worked(): void
    {
        $check = fn (string $text, array $config = []) => (new RestoreTest)->evaluate($this->server(config: $config), new Output($text));
        $now = 'now='.self::NOW;

        $never = $check("{$now}\nnever=1");
        $this->assertSame(Status::Warn, $never->status);
        $this->assertStringContainsString('--test-restore', (string) (new RestoreTest)->advice($this->server()));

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
        $this->assertFalse((new RestoreTest)->applies($this->server(['type' => 'pi-python'])));

        $this->assertSame(7, Offsite::restoreDays($this->server(config: ['restore_test_days' => 7])));
        $this->assertTrue((new RestoreTest)->applies($this->server(config: ['restore_test_days' => 0])));
        $this->assertSame(30, Offsite::restoreDays($this->server(config: ['restore_test_days' => 0])), 'never off');
    }

    public function test_env_sets_the_restore_interval(): void
    {
        putenv('SERVER_KIT_RESTORE_TEST_DAYS=14');
        $config = require __DIR__.'/../../config/server-kit.php';
        putenv('SERVER_KIT_RESTORE_TEST_DAYS');

        $this->assertSame(14, $config['restore_test_days']);
    }

    public function test_sftp_s3_and_spaces_are_env_values(): void
    {
        $sftp = Offsite::env('sftp', ['host' => 'box.example.com', 'user' => 'u1', 'port' => '23', 'root' => '/backups/web', 'key' => '/home/deploy/.ssh/backup_ed25519', 'fingerprint' => 'aa:bb']);
        $this->assertSame('sftp', $sftp['BACKUP_OFFSITE']);
        $this->assertSame('box.example.com', $sftp['BACKUP_SFTP_HOST']);
        $this->assertSame('aa:bb', $sftp['BACKUP_SFTP_HOST_FINGERPRINT']);

        $spaces = Offsite::env('s3', ['endpoint' => 'https://nyc3.digitaloceanspaces.com', 'region' => 'nyc3', 'bucket' => 'my-backups', 'access_key' => 'A', 'secret_key' => 'S$ecret"']);
        $this->assertSame('s3', $spaces['BACKUP_OFFSITE']);
        $this->assertSame('https://nyc3.digitaloceanspaces.com', $spaces['BACKUP_S3_ENDPOINT']);
        $this->assertSame('my-backups', $spaces['BACKUP_S3_BUCKET']);

        // A secret goes to the server's .env as it is: quoting is the .env writer's job.
        $script = ServerEnv::set($this->server(), $spaces);
        $this->assertStringContainsString('BACKUP_S3_SECRET', $script);
        $this->assertNotNull(Offsite::valueProblem("a\nb"));
        $this->assertNull(Offsite::valueProblem('pa$s w0rd/+="\''));
        $this->assertSame('league/flysystem-aws-s3-v3', Offsite::PACKAGES['s3']);
    }

    public function test_the_disks_and_the_destination_are_added_to_a_laravel_project(): void
    {
        $filesystems = "<?php\n\nreturn [\n    'default' => 'local',\n\n    'disks' => [\n\n        'local' => [\n            'driver' => 'local',\n        ],\n    ],\n];\n";
        $patched = Offsite::patchFilesystems($filesystems);
        $this->assertStringContainsString("'backup-sftp' => [", $patched);
        $this->assertStringContainsString("'backup-s3' => [", $patched);
        $this->assertStringContainsString("env('BACKUP_S3_SECRET')", $patched);
        $this->assertSame($patched, Offsite::patchFilesystems($patched), 'once is enough');
        $this->assertSame(0, (new Process(['php', '-l'], null, null, $patched))->run(), 'still PHP');
        $this->assertNull(Offsite::patchFilesystems('<?php return [];'));

        $backup = "<?php\n\nreturn [\n    'backup' => [\n        'name' => env('APP_NAME'),\n        'destination' => [\n            'filename_prefix' => '',\n            'disks' => [\n                'local',\n            ],\n        ],\n    ],\n    'monitor_backups' => [['disks' => ['local']]],\n];\n";
        $patched = Offsite::patchBackupConfig($backup);
        $this->assertStringContainsString("env('BACKUP_OFFSITE')", $patched);
        $this->assertStringContainsString("'disks' => ['local']]]", $patched, 'the monitor is left alone');
        $this->assertSame($patched, Offsite::patchBackupConfig($patched));
        $this->assertSame(0, (new Process(['php', '-l'], null, null, $patched))->run(), 'still PHP');
        $this->assertNull(Offsite::patchBackupConfig(str_replace("'local',", "'local', 's3',", $backup)), 'a destination changed by hand is not touched');
        $this->assertStringContainsString('BACKUP_OFFSITE=', Offsite::exampleLines());
    }

    public function test_the_scripts_are_valid_shell(): void
    {
        $server = $this->server();
        $scripts = [
            'list' => Offsite::listCommand($server),
            'restore' => Offsite::restoreTest($server),
            'sftp key' => Offsite::sftpKey($server, 'box.example.com', '22'),
        ];
        foreach ($scripts as $name => $script) {
            $check = new Process(['bash', '-n'], null, null, $script);
            $check->run();
            $this->assertTrue($check->isSuccessful(), "{$name}: ".$check->getErrorOutput());
        }
        $this->assertStringContainsString('runuser -u "$a" -- php -r', Offsite::listCommand($server));
    }

    public function test_the_php_the_server_runs_is_valid(): void
    {
        // Run each script with stand-ins for sudo, runuser and php, and keep the PHP it would have run.
        $bin = sys_get_temp_dir().'/server-kit-bin-'.bin2hex(random_bytes(4));
        mkdir($bin);
        file_put_contents("{$bin}/sudo", "#!/bin/sh\nshift\nexec \"\$@\"\n");
        file_put_contents("{$bin}/runuser", "#!/bin/sh\nshift 3\nexec \"\$@\"\n");
        file_put_contents("{$bin}/php", "#!/bin/sh\nprintf '%s' \"\$2\" > \"\$CODE_OUT\"\necho 'where=local'\n");
        array_map(fn ($f) => chmod($f, 0755), glob("{$bin}/*"));

        $server = $this->server(['path' => $this->project]);
        foreach (['list' => Offsite::listCommand($server), 'restore' => Offsite::restoreTest($server)] as $name => $script) {
            $out = "{$bin}/{$name}.php";
            $run = new Process(['bash', '-s'], null, ['PATH' => "{$bin}:".getenv('PATH'), 'CODE_OUT' => $out], $script);
            $run->run();
            $this->assertFileExists($out, "{$name}: ".$run->getErrorOutput());
            $code = (string) file_get_contents($out);
            $this->assertStringContainsString('->bootstrap();', $code);
            $lint = new Process(['php', '-l'], null, null, '<?php '.$code);
            $lint->run();
            $this->assertTrue($lint->isSuccessful(), "{$name}: ".$lint->getOutput().$lint->getErrorOutput());
        }
        array_map('unlink', glob("{$bin}/*"));
        rmdir($bin);
    }

    private function verify(string $file): array
    {
        $process = new Process(['bash', '-c', 'f='.escapeshellarg($file)."\n".Offsite::verify()]);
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

    public function test_the_restore_check_reads_a_real_backup(): void
    {
        if (trim((string) shell_exec('command -v unzip')) === '') {
            $this->markTestSkipped('unzip is not installed');
        }
        $dump = "CREATE TABLE users (id integer primary key, name text);\nINSERT INTO users VALUES (1,'a');\nINSERT INTO users VALUES (2,'b');\n";
        $env = ['var/www/site/.env' => 'APP_KEY=x'];

        $good = $this->verify($this->zip(['db-dumps/sqlite-site.sql' => $dump, 'var/www/site/app.php' => 'x'] + $env));
        $this->assertSame('ok', $good['result'], $good['detail'] ?? '');
        $this->assertMatchesRegularExpression('/1 tables?/', $good['detail']);
        if (trim((string) shell_exec('command -v sqlite3')) !== '') {
            $this->assertStringContainsString('2 rows', $good['detail']);
        }

        $mysql = $this->verify($this->zip(['db-dumps/mysql-site.sql' => $dump] + $env));
        $this->assertSame('ok', $mysql['result']);

        $noEnv = $this->verify($this->zip(['db-dumps/sqlite-site.sql' => $dump, 'var/www/site/app.php' => 'x']));
        $this->assertSame('failed', $noEnv['result']);
        $this->assertStringContainsString('.env', $noEnv['detail']);

        $onlyFiles = $this->verify($this->zip(['a.txt' => 'a'] + $env));
        $this->assertSame('failed', $onlyFiles['result']);
        $this->assertStringContainsString('no database dump', $onlyFiles['detail']);

        $noTables = $this->verify($this->zip(['db-dumps/sqlite-site.sql' => '-- nothing'] + $env));
        $this->assertSame('failed', $noTables['result']);

        $broken = tempnam(sys_get_temp_dir(), 'kit').'.zip';
        file_put_contents($broken, 'this is not a zip');
        $this->assertSame('failed', $this->verify($broken)['result']);

        $empty = tempnam(sys_get_temp_dir(), 'kit').'.zip';
        $this->assertSame('failed', $this->verify($empty)['result']);
    }
}
