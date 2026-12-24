<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Contracts\Console\Kernel;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;

class DeployWarnProbe extends \PaulBonnette\ServerKit\Console\DeployCommand
{
    protected $signature = 'server:warnprobe';

    public function handle(ServerRepository $servers, \PaulBonnette\ServerKit\Ssh\Ssh $ssh, ...$rest): int
    {
        $this->line('deployed, site checked');
        $this->reachWarning = \PaulBonnette\ServerKit\Setup\Provision::reachProblem($servers->find('shop'));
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
        config(['server-kit.servers' => \PaulBonnette\ServerKit\Servers\ServerList::fromEnv(\Dotenv\Dotenv::parse("SERVER_KIT_1_ALIAS=shop\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=10.1.2.5\nSERVER_KIT_1_USER=admin\nSERVER_KIT_1_URL=shop.example.com\nSERVER_KIT_1_SOURCE=git@github.com:you/shop.git\n"))]);
        $this->app->make(Kernel::class)->registerCommand(new DeployWarnProbe);

        $this->artisan('server:warnprobe')
            ->expectsOutputToContain('deployed, site checked')
            ->expectsOutputToContain('! shop.example.com points at a private address (10.1.2.5)')
            ->assertSuccessful();
    }
}
