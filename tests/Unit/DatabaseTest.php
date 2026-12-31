<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\ConfigFile;
use PaulBonnette\ServerKit\Console\DeployCommand;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Database;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/** A database service in a type's services is the app's database; none is SQLite. */
class DatabaseTest extends TestCase
{
    private function serverWith(array $services): Server
    {
        $config = ConfigFile::standard();
        $config['types']['laravel-caddy']['services'] = $services;
        $config['servers'] = ['web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'path' => '/var/www/app', 'url' => 'https://example.com']];

        return (new ServerRepository($config))->find('web');
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function databases(): array
    {
        return [
            'postgresql' => ['postgresql', 'postgresql', 'pgsql', 'php-pgsql'],
            'mysql' => ['mysql', 'mysql-server', 'mysql', 'php-mysql'],
            'mariadb' => ['mariadb', 'mariadb-server', 'mariadb', 'php-mysql'],
        ];
    }

    private static function envValues(Server $server): array
    {
        return (new \ReflectionMethod(DeployCommand::class, 'envValues'))->invoke(null, $server);
    }

    #[DataProvider('databases')]
    public function test_a_database_service_is_the_apps_database(string $service, string $package, string $connection, string $driver): void
    {
        $server = $this->serverWith(['ssh', 'caddy', 'php*-fpm', 'cron', $service]);

        $this->assertSame($service, Database::of($server));
        // setup installs and starts it, with PHP's driver
        $script = Provision::laravel($server);
        $this->assertStringContainsString("install --no-install-recommends '{$package}'", $script);
        $this->assertStringContainsString("systemctl is-active -q '{$service}'", $script);
        $this->assertContains($driver, Provision::phpPackages($server));
        $this->assertStringContainsString('reachable from this server only', implode("\n", Provision::summary($server)));
        $this->assertStringNotContainsString('only checked by health', implode("\n", Provision::summary($server)), 'setup installs it');
        // the firewall opens no port for it
        $this->assertSame(['ssh', 'caddy'], array_column((array) $server->setting('firewall.rules'), 'comment'));
        // deploy points the app at it
        $this->assertSame($connection, self::envValues($server)['DB_CONNECTION']);
        // health's services check runs it
        $this->assertContains($service, (array) $server->setting('standards.services'));
    }

    public function test_no_database_service_is_sqlite(): void
    {
        $server = $this->serverWith(['ssh', 'caddy', 'php*-fpm', 'cron']);

        $this->assertNull(Database::of($server));
        $this->assertArrayNotHasKey('DB_CONNECTION', self::envValues($server), "the app's own .env.example says (SQLite)");
        $this->assertSame('', Database::install($server), 'setup installs no database server');
        $this->assertNotContains('php-pgsql', Provision::phpPackages($server));
    }

    public function test_one_database_per_server(): void
    {
        $this->expectExceptionMessage("Type 'laravel-caddy' lists postgresql and mysql: a server has one database (or none, for SQLite).");
        $this->serverWith(['ssh', 'caddy', 'php*-fpm', 'cron', 'postgresql', 'mysql']);
    }

    public function test_a_server_sets_its_own_database_in_env(): void
    {
        $config = ConfigFile::standard();
        $config['types']['laravel-caddy']['services'][] = 'mysql';
        $config['servers'] = ServerList::fromEnv([
            'SERVER_KIT_1_ALIAS' => 'test', 'SERVER_KIT_1_HOST' => '203.0.113.9', 'SERVER_KIT_1_USER' => 'deploy', 'SERVER_KIT_1_DATABASE' => 'PostgreSQL',
            'SERVER_KIT_2_ALIAS' => 'lite', 'SERVER_KIT_2_HOST' => '203.0.113.8', 'SERVER_KIT_2_USER' => 'deploy', 'SERVER_KIT_2_DATABASE' => 'sqlite',
            'SERVER_KIT_3_ALIAS' => 'web', 'SERVER_KIT_3_HOST' => '203.0.113.7', 'SERVER_KIT_3_USER' => 'deploy',
        ]);
        $repo = new ServerRepository($config);

        $this->assertSame('postgresql', Database::of($repo->find('test')), "instead of its type's mysql");
        $this->assertNotContains('mysql', (array) $repo->find('test')->setting('standards.services'));
        $this->assertSame('pgsql', self::envValues($repo->find('test'))['DB_CONNECTION']);
        $this->assertNull(Database::of($repo->find('lite')), 'sqlite: no database server');
        $this->assertSame('mysql', Database::of($repo->find('web')), "its type's");

        $config['servers'] = ['odd' => ['host' => '203.0.113.6', 'user' => 'deploy', 'database' => 'oracle']];
        $this->expectExceptionMessage("Server 'odd' has database 'oracle' (SERVER_KIT_n_DATABASE in .env): use postgresql, mysql, mariadb, sqlite.");
        (new ServerRepository($config))->find('odd');
    }

    public function test_mysql_and_mariadb_are_not_put_on_one_server(): void
    {
        $sites = fn (string $a, string $b, string $host = '203.0.113.9') => new ServerRepository(['servers' => [
            'shop' => ['host' => '203.0.113.9', 'user' => 'admin', 'path' => '/var/www/shop', 'url' => 'https://example.com', 'database' => $a],
            'blog' => ['host' => $host, 'user' => 'admin', 'path' => '/var/www/blog', 'url' => 'https://example.com:4430', 'database' => $b],
        ]] + ConfigFile::standard());
        $this->assertCount(2, $sites('mysql', 'postgresql')->all());
        $this->assertCount(2, $sites('mariadb', 'sqlite')->all());
        $this->assertCount(2, $sites('mysql', 'mysql')->all());
        $this->assertCount(2, $sites('mysql', 'mariadb', '203.0.113.8')->all(), 'two servers');

        // The server keeps the name of the first site, whichever is set up; a name in the settings wins.
        $names = array_map(fn ($s) => Provision::hostnameFor($s), $sites('mysql', 'postgresql')->all());
        $this->assertSame(['shop' => 'shop', 'blog' => 'shop'], $names);
        $names = array_map(fn ($s) => Provision::hostnameFor($s), $sites('mysql', 'postgresql', '203.0.113.10')->all());
        $this->assertSame('blog', $names['blog'], 'another machine');

        $this->expectExceptionMessage("shop (MySQL) and blog (MariaDB) are both on 203.0.113.9, and one server can't have the two: Ubuntu removes one to install the other. Give both sites the same SERVER_KIT_n_DATABASE in .env.");
        $sites('mysql', 'mariadb')->all();
    }

    /** Also when the other one isn't in .env: setup looks before apt removes it. */
    public function test_setup_stops_when_ubuntu_would_remove_the_other_one(): void
    {
        foreach (array_keys(Database::SERVICES) as $service) {
            $script = Database::install($this->serverWith(['ssh', 'caddy', 'php*-fpm', 'cron', $service]));
            foreach (['mysql-server', 'mariadb-server', 'postgresql', ''] as $there) {
                $run = new Process(['bash', '-c', "apt_get() { echo installs; }; asroot() { :; }; dpkg-query() { [ \"\$3\" = '{$there}' ] && echo installed; }\n{$script}"]);
                $run->run();
                $stops = ['mysql' => 'mariadb-server', 'mariadb' => 'mysql-server'][$service] ?? 'none';
                $this->assertSame($there === $stops ? 1 : 0, $run->getExitCode(), "{$service} beside '{$there}': ".$run->getOutput());
                $this->assertSame($there === $stops, str_contains($run->getOutput(), 'is on this server already, and Ubuntu would remove it'));
            }
        }
    }

    public function test_the_written_file_tells_how(): void
    {
        foreach (array_keys(Database::SERVICES) as $service) {
            $this->assertStringContainsString($service, ConfigFile::text());
        }
    }
}
