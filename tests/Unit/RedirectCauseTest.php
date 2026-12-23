<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** What sends a plain http site to https, found in the app's folder (the web server files are read from the real /etc, so only the app side is run here). */
class RedirectCauseTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sk-redir-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/app/app/Providers", 0777, true);
        mkdir("{$this->dir}/bin");
        file_put_contents("{$this->dir}/bin/sudo", "#!/bin/sh\nshift\nexec \"\$@\"\n");
        chmod("{$this->dir}/bin/sudo", 0755);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
    }

    private function causes(): string
    {
        $p = new Process(['bash', '-c', DeployScripts::redirectCause("{$this->dir}/app", 'no-such-site.invalid')], null, ['PATH' => "{$this->dir}/bin:/usr/bin:/bin"]);
        $p->run();

        return $p->getOutput();
    }

    public function test_an_https_app_url_and_a_forced_scheme_are_found(): void
    {
        file_put_contents("{$this->dir}/app/.env", "APP_NAME=x\nAPP_URL=\"https://shop.example.com\"\n");
        file_put_contents("{$this->dir}/app/app/Providers/AppServiceProvider.php", "<?php\nclass P { function boot() { URL::forceScheme('https'); } }\n");

        $out = $this->causes();
        $this->assertStringContainsString('cause=app-url|https://shop.example.com', $out);
        $this->assertStringContainsString('cause=app-code|app/Providers/AppServiceProvider.php:2:', $out);
    }

    public function test_a_clean_app_finds_nothing(): void
    {
        file_put_contents("{$this->dir}/app/.env", "APP_URL=http://shop.example.com\n");
        $this->assertStringNotContainsString('cause=app', $this->causes());
    }
}
