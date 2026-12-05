<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;

class ServerListTest extends TestCase
{
    public function test_reads_numbered_env_entries_in_order(): void
    {
        $servers = ServerList::fromEnv([
            'SERVER_KIT_2_ALIAS' => 'pi',
            'SERVER_KIT_2_HOST' => '192.168.1.40',
            'SERVER_KIT_2_ROLE' => 'python',
            'SERVER_KIT_1_ALIAS' => 'production',
            'SERVER_KIT_1_HOST' => '"203.0.113.9"',
            'SERVER_KIT_1_USER' => 'deploy',
            'SERVER_KIT_1_TAGS' => 'web, production',
            'SERVER_KIT_3_ALIAS' => 'nohostisignored',
            'SERVER_KIT_1_UNKNOWN' => 'ignored',
            'OTHER' => 'ignored',
        ]);

        $this->assertSame(['production', 'pi'], array_keys($servers));
        $this->assertSame('203.0.113.9', $servers['production']['host']);
        $this->assertSame('python', $servers['pi']['role']);
        $this->assertArrayNotHasKey('unknown', $servers['production']);
    }

    public function test_the_old_name_key_still_works_and_is_noticed(): void
    {
        $env = [
            'SERVER_KIT_1_NAME' => 'production', 'SERVER_KIT_1_HOST' => 'a',
            'SERVER_KIT_2_NAME' => 'old', 'SERVER_KIT_2_ALIAS' => 'test', 'SERVER_KIT_2_HOST' => 'b',
        ];

        $this->assertSame(['production', 'test'], array_keys(ServerList::fromEnv($env)), 'ALIAS wins over NAME');
        $this->assertSame([1], ServerList::oldNames($env));
    }

    public function test_alias_rules_and_database_names(): void
    {
        foreach (['production', 'test', 'web2', str_repeat('a', 27)] as $good) {
            $this->assertNull(Server::aliasProblem($good), $good);
        }
        foreach (['', 'web-2', 'web_2', '2web', 'Prod', 'sensor.pi', 'all', str_repeat('a', 28)] as $bad) {
            $this->assertNotNull(Server::aliasProblem($bad), $bad);
        }

        $server = $this->server(config: [], entry: []);
        $this->assertSame('web', $server->database());
        $this->assertSame('web_user', $server->databaseUser());
        $this->assertNull($server->setting('app.database_password'));
        $withPassword = ($this->repo(['servers' => ['web' => ['host' => 'a', 'db_password' => 'correct-horse-battery']]]))->find('web');
        $this->assertSame('correct-horse-battery', $withPassword->setting('app.database_password'));
    }

    public function test_only_server_kit_names_are_read(): void
    {
        $servers = ServerList::fromEnv([
            'LSK_1_NAME' => 'old',
            'LSK_1_HOST' => '203.0.113.1',
            'SERVER_KIT_SSH' => '/usr/bin/ssh',  // not a server entry
        ]);

        $this->assertSame([], $servers);
    }

    public function test_select_by_name_tag_and_all(): void
    {
        $repo = $this->repo([
            'servers' => [
                'web-1' => ['host' => 'a', 'tags' => 'web,production'],
                'web-2' => ['host' => 'b', 'tags' => ['web', 'staging']],
                'pi' => ['host' => 'c', 'role' => 'pi'],
            ],
        ]);

        $this->assertSame(['web-1', 'web-2', 'pi'], array_keys($repo->select()));
        $this->assertSame(['web-1', 'web-2', 'pi'], array_keys($repo->select(['all'])));
        $this->assertSame(['web-1', 'web-2'], array_keys($repo->select(['web'])));
        $this->assertSame(['web-2'], array_keys($repo->select(['web'], ['staging'])));
        $this->assertSame(['pi', 'web-1'], array_keys($repo->select(['pi', 'web-1'])));

        $this->expectException(\InvalidArgumentException::class);
        $repo->select(['nope']);
    }

    public function test_role_and_server_overrides_apply_in_order(): void
    {
        $repo = $this->repo([
            'servers' => [
                'staging' => ['host' => 'a'],
                'pi' => ['host' => 'b', 'role' => 'python'],
            ],
            'app' => ['expect_env' => 'production'],
            'firewall' => ['rules' => [
                ['port' => 22, 'from' => ['any']],
                ['port' => 80, 'from' => ['any']],
                ['port' => 3306, 'from' => ['10.0.0.0/8']],
            ]],
            'role_overrides' => ['python' => ['firewall.rules' => [['port' => 22, 'from' => ['any']]]]],
            'overrides' => ['staging' => [
                'app.expect_env' => 'staging',
                'firewall.rules.remove' => [3306],
                'firewall.rules.add' => [['port' => 8080, 'from' => ['198.51.100.5']]],
            ]],
        ]);

        $staging = $repo->find('staging');
        $this->assertSame('staging', $staging->setting('app.expect_env'));
        // Rules written out first, then the ports of its services that aren't there yet (caddy's 443).
        $this->assertSame(['22', '80', '8080', '443'], array_map(fn ($r) => (string) $r['port'], $staging->setting('firewall.rules')));

        $pi = $repo->find('pi');
        $this->assertSame('production', $pi->setting('app.expect_env'));
        $this->assertCount(1, $pi->setting('firewall.rules'));
    }

    public function test_overrides_for_no_server_are_found(): void
    {
        $repo = $this->repo([
            'servers' => ['website' => ['host' => 'a'], 'test' => ['host' => 'b']],
            'overrides' => ['production' => ['x' => 1], 'websit' => ['x' => 1], 'test' => ['x' => 1]],
        ]);
        $stray = $repo->strayOverrides();

        $this->assertSame(['production', 'websit'], array_keys($stray));
        $this->assertSame('website', $stray['websit']['likely']);
        $this->assertSame(['x'], $stray['production']['keys']);
        $this->assertNull($stray['production']['likely'], 'two stray entries: no guessing');
        $lines = $repo->strayOverrideLines($stray);
        $this->assertSame("Warning: config/server-kit.php overrides production, websit do not refer to any server in .env's SERVER_KIT_n_ALIAS (website, test).", $lines[0]);
        $this->assertSame("  Rename each to a server's alias, or delete it. websit → website?", $lines[1]);

        // One stray entry, one server without overrides: probably renamed.
        $one = $this->repo(['servers' => ['website' => ['host' => 'a']], 'overrides' => ['production' => ['x' => 1]]]);
        $this->assertSame('website', $one->strayOverrides()['production']['likely']);
        $this->assertSame([], ($this->repo(['overrides' => ['production' => []]]))->strayOverrides());
    }

    public function test_ssh_from_addresses(): void
    {
        $this->assertSame(['203.0.113.7', '10.0.0.0/8'], ServerList::addresses(' 203.0.113.7, 10.0.0.0/8 ,,203.0.113.7'));
        $this->assertSame([], ServerList::addresses(null));
        $this->assertSame([], ServerList::addresses(''));

        // The package default: SSH only from the 'admin' source, which is empty until set.
        $defaults = require __DIR__.'/../../config/server-kit.php';
        $this->assertSame(['22/tcp' => 'admin'], $defaults['services']['ssh']);
        foreach ($defaults['types'] as $type) {
            $this->assertContains('ssh', $type['services']);
        }
        $this->assertFalse($defaults['firewall']['ssh_from_anywhere']);

        // SERVER_KIT_n_SSH_FROM replaces the admin source for that server only.
        $servers = ServerList::fromEnv([
            'SERVER_KIT_1_NAME' => 'web', 'SERVER_KIT_1_HOST' => 'a', 'SERVER_KIT_1_SSH_FROM' => '198.51.100.1, 198.51.100.2',
            'SERVER_KIT_2_NAME' => 'pi', 'SERVER_KIT_2_HOST' => 'b',
        ]);
        $this->assertSame('198.51.100.1, 198.51.100.2', $servers['web']['ssh_from']);

        $repo = $this->repo(['servers' => $servers, 'firewall' => ['sources' => ['admin' => ['203.0.113.7']]]]);
        $this->assertSame(['198.51.100.1', '198.51.100.2'], $repo->find('web')->setting('firewall.sources.admin'));
        $this->assertSame(['203.0.113.7'], $repo->find('pi')->setting('firewall.sources.admin'));
    }

    public function test_old_pi_role_name_means_python(): void
    {
        $repo = $this->repo(['servers' => ['sensor' => ['host' => 'a', 'role' => 'pi']]]);

        $this->assertSame('python', $repo->find('sensor')->role);
    }

    /** A repository with the package's standard types and services, like a real project. */
    private function repo(array $config): ServerRepository
    {
        $defaults = require __DIR__.'/../../config/server-kit.php';

        return new ServerRepository($config + ['types' => $defaults['types'], 'services' => $defaults['services']]);
    }
}
