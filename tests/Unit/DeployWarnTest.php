<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use PaulBonnette\ServerKit\Console\DeployCommand;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;

class DeployWarnProbe extends DeployCommand
{
    protected $signature = 'server:warnprobe';

    public function handle(ServerRepository $servers, Ssh $ssh, ...$rest): int
    {
        $this->line('deployed, site checked');
        $this->reachWarning = Provision::reachProblem($servers->find('shop'));
        $this->warnAboutReach();

        return self::SUCCESS;
    }
}

class DeployWarnTest extends TestCase
{
    protected function tearDown(): void
    {
        Dns::$resolver = null;
        parent::tearDown();
    }

    public function test_the_private_address_warning_comes_after_everything_else(): void
    {
        Dns::$resolver = fn () => ['10.1.2.5'];
        config(['server-kit.servers' => ServerList::fromEnv(Dotenv::parse("SERVER_KIT_1_ALIAS=shop\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=10.1.2.5\nSERVER_KIT_1_USER=admin\nSERVER_KIT_1_URL=shop.example.com\nSERVER_KIT_1_SOURCE=git@github.com:you/shop.git\n"))]);
        $this->app->make(Kernel::class)->registerCommand(new DeployWarnProbe);

        $this->artisan('server:warnprobe')
            ->expectsOutputToContain('deployed, site checked')
            ->expectsOutputToContain('! shop.example.com points at a private address (10.1.2.5)')
            ->assertSuccessful();
    }
}
