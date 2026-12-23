<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\Preflight;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class PreflightTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-preflight-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->dir.'/bootstrap/cache', 0777, true);
        mkdir($this->dir.'/storage/app/public', 0777, true);
        mkdir($this->dir.'/public', 0777, true);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-r', $this->dir]))->run();
        parent::tearDown();
    }

    protected function server(array $entry = [], array $config = []): \PaulBonnette\ServerKit\Servers\Server
    {
        return parent::server($entry + ['path' => $this->dir], $config + ['app.preflight_migrations' => false]);
    }

    /** Runs the check's real shell command on this computer against the temporary app folder, and evaluates it. */
    private function run_(string $env, ?string $example = null, array $entry = [], array $config = []): \PaulBonnette\ServerKit\Health\Result
    {
        file_put_contents($this->dir.'/.env', $env);
        if ($example !== null) {
            file_put_contents($this->dir.'/.env.example', $example);
        }
        $server = $this->server($entry, $config);
        $check = new Preflight;
        $process = new Process(['bash', '-c', "asroot() { \"\$@\"; }\n".$check->command($server)]);
        $process->run();

        return $check->evaluate($server, new Output($process->getOutput()));
    }

    public function test_a_clean_env_passes(): void
    {
        $result = $this->run_("APP_ENV=production\nMAIL_MAILER=smtp\nSESSION_DRIVER=database\nDB_PASSWORD=\"a-long-random-thing\"\n", "APP_ENV=\nMAIL_MAILER=\n");
        $this->assertSame(Status::Ok, $result->status, $result->message);
    }

    public function test_duplicates_missing_keys_and_placeholders_are_named_but_no_values_are_shown(): void
    {
        $result = $this->run_("APP_ENV=production\nAPP_NAME=one\nAPP_NAME=two\nSTRIPE_WEBHOOK=your-webhook-secret\nSOME_URL=<set me>\n", "APP_ENV=\nAPP_NAME=\nNEW_FEATURE_FLAG=\n# COMMENTED=1\n");
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('defined twice in .env, and only the first counts: APP_NAME', $result->message);
        $this->assertStringContainsString('in .env.example but not in .env', $result->message);
        $this->assertStringContainsString('NEW_FEATURE_FLAG', $result->message);
        $this->assertStringNotContainsString('COMMENTED', $result->message);
        $this->assertStringContainsString('still a placeholder value: ', $result->message);
        $this->assertStringContainsString('STRIPE_WEBHOOK', $result->message);
        $this->assertStringContainsString('SOME_URL', $result->message);
        $this->assertStringNotContainsString('your-webhook-secret', $result->message.$result->hint);
        $this->assertStringNotContainsString('set me', $result->message.$result->hint);
    }

    public function test_a_password_anyone_would_guess_fails(): void
    {
        $result = $this->run_("APP_ENV=production\nDB_PASSWORD=password\nREDIS_PASSWORD=Xk3-long-and-fine\n");
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('DB_PASSWORD', $result->message);
        $this->assertStringNotContainsString('REDIS_PASSWORD', $result->message);
        $this->assertStringNotContainsString('password,', $result->message);
    }

    public function test_test_mode_payment_keys_fail_on_production_only(): void
    {
        $env = "STRIPE_KEY=pk_test_abc123\nSTRIPE_SECRET=sk_test_abc123\nPAYPAL_SANDBOX=true\nMOLLIE_KEY=test_abcdef\nAPP_ENV=%s\n";
        $prod = $this->run_(sprintf($env, 'production'));
        $this->assertSame(Status::Fail, $prod->status);
        foreach (['STRIPE_KEY', 'STRIPE_SECRET', 'PAYPAL_SANDBOX', 'MOLLIE_KEY'] as $key) {
            $this->assertStringContainsString($key, $prod->message);
        }
        $this->assertStringNotContainsString('abc123', $prod->message.$prod->hint);
        $local = $this->run_(sprintf($env, 'local'));
        $this->assertSame(Status::Ok, $local->status, 'test keys are right for a local app');
    }

    public function test_mail_session_cache_and_queue_settings_that_lose_things(): void
    {
        $result = $this->run_("APP_ENV=production\nMAIL_MAILER=log\nSESSION_DRIVER=array\nCACHE_STORE=array\nQUEUE_CONNECTION=sync\n", null, [], ['app.queue_workers' => 2]);
        $this->assertSame(Status::Fail, $result->status);
        foreach (["MAIL_MAILER is 'log'", "SESSION_DRIVER is 'array'", "the cache is 'array'", "QUEUE_CONNECTION is 'sync'"] as $text) {
            $this->assertStringContainsString($text, $result->message);
        }
        $this->assertSame(Status::Ok, $this->run_("APP_ENV=local\nMAIL_MAILER=log\nSESSION_DRIVER=array\n")->status, 'local apps may do all of that');
    }

    public function test_comments_quotes_and_export_are_read_like_dotenv(): void
    {
        $result = $this->run_("export APP_ENV=\"production\"   # live\nMAIL_MAILER='log' # not yet\nA=1 # one\n");
        $this->assertStringContainsString("MAIL_MAILER is 'log'", $result->message);
    }

    public function test_a_missing_storage_link_is_found(): void
    {
        file_put_contents($this->dir.'/storage/app/public/photo.jpg', 'x');
        file_put_contents($this->dir.'/storage/app/public/.gitignore', "*\n");
        $this->assertStringContainsString('public/storage is missing', $this->run_("APP_ENV=production\n")->message);
        symlink($this->dir.'/storage/app/public', $this->dir.'/public/storage');
        $this->assertSame(Status::Ok, $this->run_("APP_ENV=production\n")->status);
    }

    public function test_migrations_and_old_workers_are_judged_from_what_the_server_says(): void
    {
        $server = $this->server(['path' => '/var/www/shop']);
        $check = new Preflight;
        $now = time();

        $pending = $check->evaluate($server, new Output("migrations=2\nworkers_oldest={$now}\nconfig_cached={$now}\n"));
        $this->assertSame(Status::Fail, $pending->status);
        $this->assertStringContainsString('2 migrations not run', $pending->message);
        $this->assertStringContainsString('php artisan migrate --force', (string) $pending->hint);

        $old = $check->evaluate($server, new Output("migrations=0\nworkers_oldest=".($now - 3600)."\nconfig_cached={$now}\n"));
        $this->assertSame(Status::Warn, $old->status);
        $this->assertStringContainsString('queue:restart', (string) $old->hint);

        $fine = $check->evaluate($server, new Output("migrations=0\nworkers_oldest=".($now - 30)."\nconfig_cached={$now}\n"));
        $this->assertSame(Status::Ok, $fine->status);

        $unknown = $check->evaluate($server, new Output("migrations=unknown\nworkers_oldest=0\nconfig_cached=0\n"));
        $this->assertSame(Status::Ok, $unknown->status);
        $this->assertStringContainsString('migrations not checked', $unknown->message);

        $this->assertSame(Status::Skip, $check->evaluate($server, new Output("NO-ENV=yes\n"))->status);
    }

    public function test_the_migration_command_is_valid_bash_and_runs_as_the_app_user(): void
    {
        $server = parent::server(['path' => '/var/www/shop']);
        $command = (string) (new Preflight)->command($server);
        $p = new Process(['bash', '-n'], input: $command);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringContainsString('runuser -u', $command);
        $this->assertStringContainsString('migrate:status', $command);
    }

    public function test_it_is_a_laravel_check_only(): void
    {
        $check = new Preflight;
        $this->assertTrue($check->applies($this->server()));
        $this->assertFalse($check->applies($this->server(['type' => 'pi-python', 'path' => '/home/pi/x'])));
    }
}
