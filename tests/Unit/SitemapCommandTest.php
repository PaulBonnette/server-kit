<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Console\SitemapCommand;
use PaulBonnette\ServerKit\Links\SitemapSetup;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** server:sitemap: what it adds to a project, and how it makes the sitemap on the server. */
class SitemapCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-sitemap-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/routes", 0755, true);
        mkdir("{$this->dir}/public");
        mkdir("{$this->dir}/bin");
        file_put_contents("{$this->dir}/composer.json", '{"require": {}}');
        file_put_contents("{$this->dir}/.gitignore", "/vendor\n");
        file_put_contents("{$this->dir}/public/robots.txt", "User-agent: *\nDisallow:\n");
        file_put_contents("{$this->dir}/routes/console.php", "<?php\n\nuse Illuminate\\Foundation\\Inspiring;\nuse Illuminate\\Support\\Facades\\Artisan;\n\nArtisan::command('inspire', function () {\n    \$this->comment(Inspiring::quote());\n});\n");
        // Stands in for Composer: it only writes the line.
        file_put_contents("{$this->dir}/bin/composer", "#!/bin/sh\necho \"\$*\" >> {$this->dir}/composer.log\n[ ! -f {$this->dir}/refuse ] || exit 1\necho '{\"require\": {\"spatie/laravel-sitemap\": \"^8.0\"}}' > composer.json\n");
        chmod("{$this->dir}/bin/composer", 0755);
        putenv("COMPOSER_BINARY={$this->dir}/bin/composer");
        config(['server-kit.project' => $this->dir, 'server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'url' => 'https://example.com', 'source' => 'git@github.com:you/shop.git']]]);
    }

    protected function tearDown(): void
    {
        putenv('COMPOSER_BINARY');
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function text(string $file): string
    {
        return (string) file_get_contents("{$this->dir}/{$file}");
    }

    private function ssh(string $body): void
    {
        file_put_contents("{$this->dir}/ssh", "#!/bin/sh\ncat > {$this->dir}/sent\n{$body}\n");
        chmod("{$this->dir}/ssh", 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], "{$this->dir}/ssh"));
    }

    public function test_it_asks_then_adds_the_package_the_command_the_schedule_and_the_lines(): void
    {
        $this->ssh('touch '.$this->dir.'/contacted');
        $this->artisan('server:sitemap', ['server-name' => 'web'])
            ->expectsOutputToContain('run it every night at 03:00')
            ->expectsConfirmation('Add it now?', 'no')->assertFailed();
        $this->artisan('server:sitemap', ['server-name' => 'web', '--no-interaction' => true])->expectsOutputToContain('no terminal to ask in')->assertFailed();
        $this->assertFileDoesNotExist("{$this->dir}/composer.log");

        $this->artisan('server:sitemap', ['server-name' => 'web', '--yes' => true])
            ->expectsOutputToContain('composer server deploy web --commit-and-push')->assertSuccessful();
        $this->assertSame("require spatie/laravel-sitemap:^8.0 --no-interaction\n", $this->text('composer.log'));
        $this->assertStringContainsString("sitemap:generate", $this->text(SitemapSetup::COMMAND));
        $console = $this->text('routes/console.php');
        $this->assertStringContainsString("use Illuminate\\Support\\Facades\\Artisan;\nuse Illuminate\\Support\\Facades\\Schedule;\n\nArtisan::command('inspire'", $console);
        $this->assertStringEndsWith("Schedule::command('sitemap:generate')->dailyAt('03:00');\n", $console);
        $this->assertSame("/vendor\n/public/sitemap.xml\n", $this->text('.gitignore'));
        $this->assertSame("User-agent: *\nDisallow:\n\nSitemap: https://example.com/sitemap.xml\n", $this->text('public/robots.txt'));
        foreach ([SitemapSetup::COMMAND, 'routes/console.php'] as $file) {
            $this->assertSame(0, (new Process(['php', '-l', "{$this->dir}/{$file}"]))->run(), $file);
        }
        $this->assertSame([], (new SitemapSetup($this->dir))->missing(), 'a second time adds nothing');
        $this->assertFileDoesNotExist("{$this->dir}/contacted", 'the server is left alone until it is deployed');
    }

    public function test_when_composer_fails_nothing_else_is_changed(): void
    {
        touch("{$this->dir}/refuse");
        $before = $this->text('routes/console.php');
        $this->artisan('server:sitemap', ['server-name' => 'web', '--yes' => true])->expectsOutputToContain('nothing else was changed')->assertFailed();
        $this->assertSame($before, $this->text('routes/console.php'));
        $this->assertFileDoesNotExist("{$this->dir}/".SitemapSetup::COMMAND);
    }

    public function test_what_a_project_has_of_its_own_is_kept(): void
    {
        file_put_contents("{$this->dir}/composer.json", '{"require": {"spatie/laravel-sitemap": "^8.0"}}');
        file_put_contents("{$this->dir}/routes/console.php", "<?php\n\nuse Illuminate\\Support\\Facades\\Schedule;\n\nArtisan::command('sitemap:generate', fn () => 0);\n// Schedule::command('sitemap:generate')->daily();\n");
        $setup = new SitemapSetup($this->dir);
        $this->assertTrue($setup->hasCommand());
        $this->assertFalse($setup->isScheduled(), 'a comment is no schedule');

        $this->assertNull($setup->write('https://example.com'));
        $this->assertFileDoesNotExist("{$this->dir}/".SitemapSetup::COMMAND, 'the project has its own');
        $this->assertSame(1, substr_count($this->text('routes/console.php'), 'Facades\\Schedule;'));
        $this->assertTrue($setup->isScheduled());

        // A console.php with nothing in it, or none.
        foreach (["<?php\n", "<?php\n\ndeclare(strict_types=1);\n", null] as $text) {
            $text === null ? unlink("{$this->dir}/routes/console.php") : file_put_contents("{$this->dir}/routes/console.php", $text);
            (new SitemapSetup($this->dir))->write('https://example.com');
            $php = new Process(['php', '-l', "{$this->dir}/routes/console.php"]);
            $this->assertSame(0, $php->run(), $php->getOutput().$this->text('routes/console.php'));
            $this->assertStringContainsString('use Illuminate\\Support\\Facades\\Schedule;', $this->text('routes/console.php'));
        }
    }

    public function test_once_added_it_makes_the_sitemap_on_the_server(): void
    {
        file_put_contents("{$this->dir}/composer.json", '{"require": {"spatie/laravel-sitemap": "^8.0"}}');
        (new SitemapSetup($this->dir))->write('https://example.com');

        $this->ssh('echo "step=public/sitemap.xml lists 12 pages."');
        $this->artisan('server:sitemap', ['server-name' => 'web'])->expectsOutputToContain('lists 12 pages')->assertSuccessful();
        $this->ssh('echo "error=the sitemap could not be made: No pages found"; exit 1');
        $this->artisan('server:sitemap', ['server-name' => 'web'])->expectsOutputToContain('No pages found')->assertFailed();
    }

    /** The server's part, run for real with a pretend artisan. */
    public function test_the_script_says_what_happened(): void
    {
        $server = $this->server(['url' => 'https://example.com', 'source' => 'git@github.com:you/shop.git'], ['app.user' => trim((string) shell_exec('id -un'))]);
        $run = function () use ($server): array {
            $p = new Process(['bash', '-c', str_replace((string) $server->path, "{$this->dir}/www", SitemapCommand::script($server))]);
            $p->run();

            return [$p->getExitCode(), trim($p->getOutput())];
        };
        $this->assertStringContainsString('nothing is deployed yet', $run()[1]);
        mkdir("{$this->dir}/www");
        file_put_contents("{$this->dir}/www/artisan", '<?php echo "inspire\n";');
        $this->assertStringContainsString("doesn't have the sitemap command yet", $run()[1]);
        file_put_contents("{$this->dir}/www/artisan", '<?php if ($argv[1] === "list") { echo "sitemap:generate  Make it\n"; exit; } echo "\n   public/sitemap.xml lists 3 pages.\n\n";');
        $this->assertSame([0, 'step=public/sitemap.xml lists 3 pages.'], $run());
        file_put_contents("{$this->dir}/www/artisan", '<?php if ($argv[1] === "list") { echo "sitemap:generate  Make it\n"; exit; } echo "No pages found\n"; exit(1);');
        $this->assertSame([1, 'error=the sitemap could not be made: No pages found'], $run());
    }
}
