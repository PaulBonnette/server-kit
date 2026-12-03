<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;

class ServerListTest extends TestCase
{
    public function test_reads_numbered_env_entries_in_order(): void
    {
        $servers = ServerList::fromEnv([
            'SERVER_KIT_2_NAME' => 'pi',
            'SERVER_KIT_2_HOST' => '192.168.1.40',
            'SERVER_KIT_2_ROLE' => 'python',
            'SERVER_KIT_1_NAME' => 'production',
            'SERVER_KIT_1_HOST' => '"203.0.113.9"',
            'SERVER_KIT_1_USER' => 'deploy',
            'SERVER_KIT_1_TAGS' => 'web, production',
            'SERVER_KIT_3_NAME' => 'no-host-is-ignored',
            'SERVER_KIT_1_UNKNOWN' => 'ignored',
            'OTHER' => 'ignored',
        ]);

        $this->assertSame(['production', 'pi'], array_keys($servers));
        $this->assertSame('203.0.113.9', $servers['production']['host']);
        $this->assertSame('python', $servers['pi']['role']);
        $this->assertArrayNotHasKey('unknown', $servers['production']);
    }

    public function test_older_lsk_names_still_work_and_server_kit_wins(): void
    {
        $servers = ServerList::fromEnv([
            'LSK_1_NAME' => 'old',
            'LSK_1_HOST' => '203.0.113.1',
            'LSK_1_USER' => 'root',
            'SERVER_KIT_1_USER' => 'deploy',     // same number: SERVER_KIT_ wins for this key
            'LSK_2_NAME' => 'legacy-only',
            'LSK_2_HOST' => '203.0.113.2',
            'SERVER_KIT_SSH' => '/usr/bin/ssh',  // not a server entry
        ]);

        $this->assertSame(['old', 'legacy-only'], array_keys($servers));
        $this->assertSame('deploy', $servers['old']['user']);
        $this->assertSame('203.0.113.1', $servers['old']['host']);
    }

    public function test_select_by_name_tag_and_all(): void
    {
        $repo = new ServerRepository([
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
        $repo = new ServerRepository([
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
        $this->assertSame(['22', '80', '8080'], array_map(fn ($r) => (string) $r['port'], $staging->setting('firewall.rules')));

        $pi = $repo->find('pi');
        $this->assertSame('production', $pi->setting('app.expect_env'));
        $this->assertCount(1, $pi->setting('firewall.rules'));
    }

    public function test_old_pi_role_name_means_python(): void
    {
        $repo = new ServerRepository(['servers' => ['sensor' => ['host' => 'a', 'role' => 'pi']]]);

        $this->assertSame('python', $repo->find('sensor')->role);
    }
}
