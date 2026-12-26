<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\PublicFiles;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class PublicFilesTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/server-kit-public-'.getmypid();
        (new Process(['rm', '-rf', $this->folder]))->run();
        @mkdir("{$this->folder}/public/build/assets", 0755, true);
        @mkdir("{$this->folder}/storage/app/public", 0755, true);
        symlink("{$this->folder}/storage/app/public", "{$this->folder}/public/storage");
        foreach (['index.php', 'favicon.ico', 'robots.txt', 'build/assets/app.js', 'build/manifest.json'] as $file) {
            touch("{$this->folder}/public/{$file}");
        }
        touch("{$this->folder}/storage/app/public/upload-backup.zip");   // an upload: the app's business
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->folder]))->run();
        parent::tearDown();
    }

    private function run_(): Result
    {
        $server = new Server('web', '203.0.113.9', path: $this->folder);
        $check = new PublicFiles;
        $script = new Process(['bash', '-c', "asroot() { \"\$@\"; }\n".$check->command($server)]);
        $script->run();

        return $check->evaluate($server, new Output($script->getOutput()));
    }

    public function test_a_clean_public_folder(): void
    {
        $result = $this->run_();

        $this->assertSame(Status::Ok, $result->status, $result->message);
        $this->assertSame('public/: nothing private in it', $result->message);
    }

    public function test_private_files_in_public_are_found_whatever_their_names(): void
    {
        foreach (['mysite-backup-2026.zip', 'old/dump.sql', '.env.bak', 'phpinfo.php', 'index.php~'] as $file) {
            @mkdir(dirname("{$this->folder}/public/{$file}"), 0755, true);
            touch("{$this->folder}/public/{$file}");
        }
        @mkdir("{$this->folder}/public/.git");
        touch("{$this->folder}/public/build/assets/build.log");   // public/build is deploy's: left out

        $result = $this->run_();

        $this->assertSame(Status::Fail, $result->status);
        $this->assertEqualsCanonicalizing(
            ['mysite-backup-2026.zip', 'old/dump.sql', '.env.bak', 'phpinfo.php', 'index.php~', '.git/'],
            $result->details,
        );
        $this->assertStringContainsString('bots guess names like these', (string) $result->hint);
    }

    public function test_nothing_deployed_yet(): void
    {
        (new Process(['rm', '-rf', "{$this->folder}/public"]))->run();

        $this->assertSame(Status::Skip, $this->run_()->status);
    }
}
