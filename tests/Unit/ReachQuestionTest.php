<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use PaulBonnette\ServerKit\Console\SetupCommand;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** The "How is it reached?" question of setup, run on its own (the rest of setup needs a server). */
class ReachProbe extends SetupCommand
{
    protected $signature = 'server:reachprobe {--server=} {--yes}';

    public function handle(ServerRepository $servers, Ssh $ssh, HealthRunner $runner): int
    {
        $server = $this->askReach($servers->find('shop'));
        $this->line($server === null ? 'stopped' : 'dns='.(string) $server->setting('app.dns', 'unset'));

        return self::SUCCESS;
    }
}

class ReachQuestionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-reach-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents("{$this->dir}/.env", "SERVER_KIT_1_ALIAS=shop\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=10.1.2.5\nSERVER_KIT_1_USER=admin\nSERVER_KIT_1_URL=shop.example.com\nSERVER_KIT_1_SOURCE=git@github.com:you/shop.git\n");
        $this->app->useEnvironmentPath($this->dir);
        config(['server-kit.servers' => ServerList::fromEnv(Dotenv::parse((string) file_get_contents("{$this->dir}/.env")))]);
        $this->app->make(Kernel::class)->registerCommand(new ReachProbe);
    }

    protected function tearDown(): void
    {
        Dns::$resolver = null;
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_a_private_domain_is_asked_how_its_certificate_comes_and_cloudflare_is_written_to_env(): void
    {
        Dns::$resolver = fn () => ['10.1.2.5'];
        $token = str_repeat('aB3_-', 8);

        $this->artisan('server:reachprobe')
            ->expectsOutputToContain('How will shop.example.com (on a private network) obtain its https certificate')
            ->expectsOutputToContain('[0] Skip (I\'ll take care of it)')
            ->expectsOutputToContain('[1] Cloudflare DNS (a token, then it renews itself) (default)')
            ->expectsOutputToContain('[2] Manual DNS (you add a TXT record every ~60 days)')
            ->expectsQuestion('Choose', '1')
            ->expectsOutputToContain('DNS only (grey cloud)')
            ->expectsQuestion('Cloudflare API token (hidden)', $token)
            ->expectsOutputToContain('.env: added SERVER_KIT_1_DNS=cloudflare')
            ->expectsOutputToContain('(the value is not shown)')
            ->expectsOutputToContain('dns=cloudflare')
            ->doesntExpectOutputToContain($token)
            ->assertSuccessful();

        $env = (string) file_get_contents("{$this->dir}/.env");
        $this->assertStringContainsString("SERVER_KIT_1_DNS=cloudflare\n", $env);
        $this->assertStringContainsString("SERVER_KIT_1_DNS_TOKEN={$token}", $env);
    }

    public function test_none_and_manual_are_remembered_without_a_token(): void
    {
        Dns::$resolver = fn () => ['10.1.2.5'];

        $this->artisan('server:reachprobe')->expectsQuestion('Choose', '0')->expectsOutputToContain('dns=none')->assertSuccessful();
        $this->assertStringContainsString("SERVER_KIT_1_DNS=none\n", (string) file_get_contents("{$this->dir}/.env"));

        $this->artisan('server:reachprobe')->expectsOutputToContain('dns=none')->assertSuccessful();   // decided: not asked again
        $this->assertSame(1, substr_count((string) file_get_contents("{$this->dir}/.env"), 'SERVER_KIT_1_DNS='));
    }

    public function test_manual_says_what_to_run_next(): void
    {
        Dns::$resolver = fn () => ['10.1.2.5'];

        $this->artisan('server:reachprobe')
            ->expectsQuestion('Choose', '2')
            ->expectsOutputToContain('composer server certificate shop')
            ->expectsOutputToContain('dns=manual')
            ->assertSuccessful();
        $this->assertStringNotContainsString('DNS_TOKEN', (string) file_get_contents("{$this->dir}/.env"));
    }

    public function test_a_public_domain_is_not_asked_and_nothing_changes(): void
    {
        Dns::$resolver = fn () => ['203.0.113.9'];
        $before = (string) file_get_contents("{$this->dir}/.env");

        $this->artisan('server:reachprobe')->expectsOutputToContain('dns=unset')->assertSuccessful();
        $this->assertSame($before, (string) file_get_contents("{$this->dir}/.env"));
    }

    public function test_a_token_of_the_wrong_shape_is_refused_and_asked_again(): void
    {
        Dns::$resolver = fn () => ['10.1.2.5'];

        $this->artisan('server:reachprobe')
            ->expectsQuestion('Choose', '1')
            ->expectsQuestion('Cloudflare API token (hidden)', 'not a token')
            ->expectsOutputToContain("That doesn't look like an API token")
            ->expectsQuestion('Cloudflare API token (hidden)', '')
            ->expectsOutputToContain('Left undecided')
            ->expectsOutputToContain('dns=unset')
            ->assertSuccessful();
        $this->assertStringNotContainsString('DNS', (string) file_get_contents("{$this->dir}/.env"));
    }
}
