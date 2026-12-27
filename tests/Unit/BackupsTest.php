<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Console\BackupsCommand;
use PaulBonnette\ServerKit\Console\ExcuseCommand;
use PaulBonnette\ServerKit\Health\Checks\BackupAge;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;

class BackupsTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = sys_get_temp_dir().'/server-kit-backups-'.bin2hex(random_bytes(4));
        mkdir($this->project);
        config(['server-kit.project' => $this->project]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->project));
        parent::tearDown();
    }

    private function withSpatie(): void
    {
        file_put_contents("{$this->project}/composer.json", '{"require": {"spatie/laravel-backup": "^10.0"}}');
    }

    public function test_spatie_in_the_project_is_what_makes_backups(): void
    {
        $server = $this->server(['path' => '/var/www/site']);
        $this->assertNull(Backups::settings($server));
        $this->assertNotContains('sqlite3', Provision::phpPackages($server));

        $this->withSpatie();
        $this->assertSame('storage/app/private', Backups::settings($server)['path']);
        $this->assertStringContainsString("-type f -name '*.zip'", (new BackupAge)->command($server));
        $this->assertContains('php-zip', Provision::phpPackages($server));
        $this->assertContains('sqlite3', Provision::phpPackages($server));

        $result = (new BackupAge)->evaluate($server, new Output('now='.time()."\ncount=0"));
        $this->assertStringContainsString('composer server backups --server=web', (new BackupAge)->advice($server));
        $this->assertContains($result->status, [Status::Warn, Status::Fail]);
    }

    public function test_no_backups_offers_the_setup(): void
    {
        $off = (new BackupAge)->evaluate($this->server(['path' => '/var/www/site']), null);
        $this->assertStringContainsString('composer server backups', (string) $off->hint);
    }

    public function test_the_schedule_is_added_with_its_import(): void
    {
        $code = BackupsCommand::scheduled("<?php\n\nuse Illuminate\\Support\\Facades\\Artisan;\n\nArtisan::command('inspire', fn () => null);\n");
        $this->assertSame(1, substr_count($code, 'use Illuminate\Support\Facades\Schedule;'));
        $this->assertStringContainsString("Schedule::command('backup:run --disable-notifications')->dailyAt('03:00');", $code);

        $bare = BackupsCommand::scheduled("<?php\n");
        $this->assertStringStartsWith("<?php\n\nuse Illuminate\\Support\\Facades\\Schedule;\n", $bare);
    }

    public function test_a_python_server_has_no_backups_to_set_up(): void
    {
        config(['server-kit.servers' => ['pi' => ['host' => '203.0.113.9', 'user' => 'admin', 'type' => 'pi-python']]]);

        $this->artisan('server:backups', ['--server' => 'pi', '--no-interaction' => true])
            ->expectsOutputToContain('keeps nothing worth backing up')
            ->assertFailed();
    }

    public function test_the_old_backups_setting_is_said_to_be_gone(): void
    {
        $this->withSpatie();
        config([
            'server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'path' => '/var/www/site', 'type' => 'laravel-caddy']],
            'server-kit.backups' => ['path' => 'storage/app/backups'],
        ]);

        $this->artisan('server:backups', ['--server' => 'web', '--offsite' => true, '--no-interaction' => true])
            ->expectsOutputToContain("isn't used any more")
            ->assertSuccessful();
    }

    private function schedule(string $line): void
    {
        file_put_contents("{$this->project}/composer.json", '{"require": {}}');
        is_dir("{$this->project}/routes") || mkdir("{$this->project}/routes");
        file_put_contents("{$this->project}/routes/console.php", "<?php\n\n{$line}\n");
    }

    public function test_a_backup_of_the_projects_own_is_not_called_no_backups(): void
    {
        foreach ([
            "Schedule::command('backup:database')->dailyAt('03:00');" => 'backup:database',
            'Schedule::command(\\App\\Console\\Commands\\BackupDatabase::class)->daily();' => 'BackupDatabase',
            '$schedule->command("db:backup --quiet")->daily();' => 'db:backup',
            "// Schedule::command('backup:database')->daily();" => null,
            "Schedule::command('backup:run')->daily();" => null,
            "Schedule::command('sitemap:generate')->daily();" => null,
        ] as $line => $own) {
            $this->schedule($line);
            $this->assertSame($own, Backups::own($this->project), $line);
        }
        $server = $this->server(['path' => '/var/www/site']);
        $this->assertStringContainsString('there are no backups', (new BackupAge)->evaluate($server, null)->message);
        $this->schedule("Schedule::command('backup:database')->daily();");
        $result = (new BackupAge)->evaluate($server, null);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertSame("this project makes its own (backup:database), which server-kit can't check", $result->message);
    }

    public function test_the_error_can_be_excused_from_the_question(): void
    {
        $this->schedule("Schedule::command('backup:database')->daily();");
        file_put_contents("{$this->project}/.env", "SERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=deploy\nSERVER_KIT_1_PATH=/var/www/site\n");
        $this->app->useEnvironmentPath($this->project);
        config(['server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'path' => '/var/www/site', 'type' => 'laravel-caddy']]]);

        $this->artisan('server:backups', ['--server' => 'web'])
            ->expectsOutputToContain('This project makes its own: backup:database')
            ->expectsQuestion('Choose', '0')->expectsOutputToContain('Nothing was changed')->assertFailed();

        $this->artisan('server:backups', ['--server' => 'web'])
            ->expectsQuestion('Choose', '2')
            ->expectsOutputToContain('composer server excuse --server=web --check=backups')
            ->expectsQuestion('Why excused', 'the host copies the server')
            ->expectsQuestion('Until what date (YYYY-MM-DD) or forever', 'forever')
            ->expectsOutputToContain('✓ excused forever  (to remove it: add --remove)')
            ->assertSuccessful();
        $this->assertStringContainsString('SERVER_KIT_1_EXCUSE_BACKUPS="the host copies the server"', (string) file_get_contents("{$this->project}/.env"));
        $this->assertFalse(config(ExcuseCommand::OFFERED));
    }
}
