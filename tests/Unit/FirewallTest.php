<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Firewall\UfwStatus;
use PHPUnit\Framework\TestCase;

class FirewallTest extends TestCase
{
    private const UFW = <<<'TXT'
    Status: active
    Logging: on (low)
    Default: deny (incoming), allow (outgoing), disabled (routed)
    New profiles: skip

    To                         Action      From
    --                         ------      ----
    22/tcp                     ALLOW IN    192.168.1.1                # SSH router
    22/tcp                     ALLOW IN    198.51.100.10
    80/tcp                     ALLOW IN    198.51.100.5
    443                        ALLOW IN    Anywhere
    6001:6002/tcp              ALLOW IN    Anywhere
    25/tcp                     DENY IN     Anywhere
    443 (v6)                   ALLOW IN    Anywhere (v6)
    6001:6002/tcp (v6)         ALLOW IN    Anywhere (v6)
    TXT;

    public function test_parses_ufw_status_verbose(): void
    {
        $status = UfwStatus::parse(self::UFW);

        $this->assertTrue($status->active);
        $this->assertSame('deny', $status->defaultIncoming);

        $keys = array_map(fn ($r) => $r->key(), $status->rules);
        sort($keys);
        $this->assertSame([
            '22/tcp from 192.168.1.1',
            '22/tcp from 198.51.100.10',
            '443/tcp from any',     // "443" with no protocol means tcp and udp
            '443/udp from any',
            '6001:6002/tcp from any',
            '80/tcp from 198.51.100.5',
        ], $keys);
    }

    public function test_who_can_reach_ssh_now(): void
    {
        $numbered = fn (string $rows) => "Status: active\n\n     To                         Action      From\n     --                         ------      ----\n{$rows}";

        $this->assertSame(['any'], UfwStatus::reachableFrom('Status: inactive', 22));
        $this->assertSame(['any'], UfwStatus::reachableFrom($numbered("[ 1] 22/tcp                     ALLOW IN    Anywhere\n[ 2] 80/tcp                     ALLOW IN    Anywhere\n"), 22));
        $this->assertSame(['any'], UfwStatus::reachableFrom($numbered("[ 1] OpenSSH                    ALLOW IN    Anywhere\n"), 22));
        $this->assertSame(['198.51.100.7'], UfwStatus::reachableFrom($numbered("[ 1] 22/tcp                     ALLOW IN    198.51.100.7\n[ 2] 443                        ALLOW IN    Anywhere\n"), 22));
        $this->assertSame([], UfwStatus::reachableFrom($numbered("[ 1] 80/tcp                     ALLOW IN    Anywhere\n"), 22));
        $this->assertSame(['any'], UfwStatus::reachableFrom($numbered("[ 1] 2222/tcp                   ALLOW IN    Anywhere\n"), 2222));
    }

    public function test_inactive_firewall(): void
    {
        $status = UfwStatus::parse("Status: inactive\n");
        $this->assertFalse($status->active);
        $this->assertSame([], $status->rules);
    }

    public function test_compare_finds_missing_and_unexpected_rules_per_port(): void
    {
        $policy = FirewallPolicy::fromConfig([
            'sources' => [
                'any' => ['0.0.0.0/0', '::/0'],
                'router' => ['192.168.1.1'],
                'office' => ['198.51.100.10'],
                'proxy' => ['198.51.100.5'],
            ],
            'rules' => [
                ['port' => 22, 'proto' => 'tcp', 'from' => ['router', 'office']],
                ['port' => 80, 'proto' => 'tcp', 'from' => ['proxy']],
                ['port' => 443, 'proto' => 'tcp', 'from' => ['proxy']],
            ],
        ]);

        $diff = $policy->compare(UfwStatus::parse(self::UFW));

        $this->assertSame(['443/tcp from 198.51.100.5'], array_map(fn ($r) => $r->key(), $diff['missing']));
        $this->assertSame(
            ['443/tcp from any', '443/udp from any', '6001:6002/tcp from any'],
            array_map(fn ($r) => $r->key(), $diff['unexpected']),
        );
        $this->assertCount(3, $diff['matched']);
    }

    public function test_rejects_invalid_addresses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'198.51.100.300' is not a valid IP");

        FirewallPolicy::fromConfig([
            'sources' => ['office' => ['198.51.100.300']],
            'rules' => [['port' => 22, 'from' => ['office']]],
        ]);
    }

    public function test_raw_ips_cidrs_and_any_protocol(): void
    {
        $policy = FirewallPolicy::fromConfig([
            'rules' => [['port' => '6001:6002', 'proto' => 'any', 'from' => ['10.0.0.0/8', 'Anywhere']]],
        ]);

        $this->assertSame([
            '6001:6002/tcp from 10.0.0.0/8',
            '6001:6002/udp from 10.0.0.0/8',
            '6001:6002/tcp from any',
            '6001:6002/udp from any',
        ], array_map(fn ($r) => $r->key(), $policy->rules));
    }

    public function test_unknown_source_name_is_an_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FirewallPolicy::fromConfig(['rules' => [['port' => 22, 'from' => ['offfice']]]]);
    }

    public function test_open_ports_in_a_few_words(): void
    {
        $status = fn (string $rules) => \PaulBonnette\ServerKit\Firewall\UfwStatus::parse("Status: active\n\nTo                         Action      From\n--                         ------      ----\n{$rules}");
        $open = fn (string $rules) => \PaulBonnette\ServerKit\Health\Checks\Firewall::openPorts($status($rules)->rules);

        $this->assertSame('<fg=gray>22</> <fg=gray>80</> <fg=white>443</>', $open(
            "22/tcp                     ALLOW       198.51.100.7\n80/tcp                     ALLOW       192.168.1.0/24\n443/tcp                    ALLOW       Anywhere\n443/tcp (v6)               ALLOW       Anywhere (v6)\n"
        ), 'in port order: white to anyone, gray to some addresses');
        $this->assertSame('<fg=white>53/udp</>', $open("53/udp                     ALLOW       Anywhere\n"));
        $this->assertSame('<fg=gray>nothing open</>', $open(''));
    }
}
