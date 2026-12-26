<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Console\BackupsCommand;
use PaulBonnette\ServerKit\Health\Checks\BackupAge;
use PaulBonnette\ServerKit\Health\Output;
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
        @unlink("{$this->project}/composer.json");
        @rmdir($this->project);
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
        $this->assertContains($result->status, [\PaulBonnette\ServerKit\Health\Status::Warn, \PaulBonnette\ServerKit\Health\Status::Fail]);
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
}
