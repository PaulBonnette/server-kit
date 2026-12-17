<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Console\BackupsCommand;
use PaulBonnette\ServerKit\Health\Checks\BackupAge;
use PaulBonnette\ServerKit\Health\Fixes;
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

    public function test_a_project_with_spatie_needs_no_setting(): void
    {
        $server = $this->server(['path' => '/var/www/site'], ['backups' => false]);
        $this->assertNull(Backups::settings($server));
        $this->assertNotContains('sqlite3', Provision::phpPackages($server));

        $this->withSpatie();
        $this->assertSame('storage/app/private', Backups::settings($server)['path']);
        $this->assertStringContainsString("-type f -name '*.zip'", (new BackupAge)->command($server));
        $this->assertContains('php-zip', Provision::phpPackages($server));
        $this->assertContains('sqlite3', Provision::phpPackages($server));

        $result = (new BackupAge)->evaluate($server, new Output('now='.time()."\ncount=0"));
        $this->assertStringContainsString('composer server backups --server=web', (new BackupAge)->advice($server));
        $this->assertSame(['backups'], Fixes::of('backups', $result->withHint((new BackupAge)->advice($server))));
    }

    public function test_no_backups_offers_the_setup_and_a_job_of_your_own_is_only_explained(): void
    {
        $off = (new BackupAge)->evaluate($this->server(config: ['backups' => false]), null);
        $this->assertSame(['backups'], Fixes::of('backups', $off));

        $own = $this->server(['path' => '/var/www/site'], ['backups' => ['path' => 'storage/app/backups']]);
        $advice = (new BackupAge)->advice($own);
        $this->assertStringContainsString("ls -lt '/var/www/site/storage/app/backups'", $advice);
        $this->assertSame([], Fixes::of('backups', (new BackupAge)->evaluate($own, new Output('now=1'."\ncount=0"))->withHint($advice)));
    }

    public function test_the_schedule_is_added_with_its_import(): void
    {
        $code = BackupsCommand::scheduled("<?php\n\nuse Illuminate\\Support\\Facades\\Artisan;\n\nArtisan::command('inspire', fn () => null);\n");
        $this->assertSame(1, substr_count($code, 'use Illuminate\Support\Facades\Schedule;'));
        $this->assertStringContainsString("Schedule::command('backup:run --disable-notifications')->dailyAt('03:00');", $code);

        $bare = BackupsCommand::scheduled("<?php\n");
        $this->assertStringStartsWith("<?php\n\nuse Illuminate\\Support\\Facades\\Schedule;\n", $bare);
    }

    public function test_the_command_leaves_a_backup_job_of_your_own_alone(): void
    {
        config([
            'server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'path' => '/var/www/site', 'type' => 'laravel-caddy']],
            'server-kit.backups' => ['path' => 'storage/app/backups'],
        ]);

        $this->artisan('server:backups', ['--server' => 'web', '--no-interaction' => true])
            ->expectsOutputToContain('a backup job of its own')
            ->assertSuccessful();
        $this->assertFileDoesNotExist("{$this->project}/routes/console.php");
    }
}
