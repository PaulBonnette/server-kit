<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Firewall\FirewallPlan;
use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Health\Checks\Services;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;

class ProvisionTest extends TestCase
{
    private function policy(array $rules, array $sources = []): FirewallPolicy
    {
        return FirewallPolicy::fromConfig(['sources' => $sources + ['any' => ['0.0.0.0/0', '::/0']], 'rules' => $rules]);
    }

    public function test_ip_ranges(): void
    {
        $this->assertTrue(FirewallPolicy::inRange('192.168.1.77', '192.168.1.0/24'));
        $this->assertFalse(FirewallPolicy::inRange('192.168.2.77', '192.168.1.0/24'));
        $this->assertTrue(FirewallPolicy::inRange('10.20.30.40', '10.0.0.0/8'));
        $this->assertTrue(FirewallPolicy::inRange('172.16.5.4', '172.16.0.0/12'));
        $this->assertFalse(FirewallPolicy::inRange('172.32.5.4', '172.16.0.0/12'));
        $this->assertTrue(FirewallPolicy::inRange('203.0.113.9', '203.0.113.9'));
        $this->assertTrue(FirewallPolicy::inRange('2001:db8::1', '2001:db8::/32'));
        $this->assertFalse(FirewallPolicy::inRange('2001:db9::1', '2001:db8::/32'));
        $this->assertFalse(FirewallPolicy::inRange('192.168.1.1', '2001:db8::/32'));
    }

    public function test_allows_checks_port_protocol_and_source(): void
    {
        $policy = $this->policy([
            ['port' => 22, 'proto' => 'tcp', 'from' => ['office']],
            ['port' => '6000:6010', 'proto' => 'tcp', 'from' => ['any']],
        ], ['office' => ['198.51.100.0/24']]);

        $this->assertTrue($policy->allows('198.51.100.7', 22));
        $this->assertFalse($policy->allows('203.0.113.9', 22), 'not the office');
        $this->assertFalse($policy->allows('198.51.100.7', 22, 'udp'));
        $this->assertTrue($policy->allows('203.0.113.9', 6005));
        $this->assertFalse($policy->allows('203.0.113.9', 80));
    }

    public function test_additions_only_add_missing_rules_and_switch_on_last(): void
    {
        $policy = $this->policy([
            ['port' => 22, 'proto' => 'tcp', 'from' => ['198.51.100.10'], 'comment' => "SSH: office's"],
            ['port' => 443, 'proto' => 'tcp', 'from' => ['any']],
        ]);
        $numbered = "Status: active\n\n     To                         Action      From\n     --                         ------      ----\n[ 1] 443/tcp                    ALLOW IN    Anywhere\n";

        $plan = FirewallPlan::additions($policy, $numbered);

        $this->assertSame(['allow 22/tcp from 198.51.100.10'], $plan->summary);
        $this->assertSame('asroot ufw --force enable >/dev/null', $plan->commands[array_key_last($plan->commands)]);
        $this->assertStringContainsString("ufw allow proto tcp from '198.51.100.10' to any port '22' comment 'SSH: office'\\''s'", implode("\n", $plan->commands));
        $this->assertStringContainsString("ufw default 'deny' incoming", $plan->commands[0]);
    }

    public function test_removals_delete_unexpected_lines_highest_number_first(): void
    {
        $policy = $this->policy([['port' => 22, 'proto' => 'tcp', 'from' => ['any']]]);
        $numbered = <<<'TXT'
        Status: active

             To                         Action      From
             --                         ------      ----
        [ 1] 22/tcp                     ALLOW IN    Anywhere
        [ 2] 8080/tcp                   ALLOW IN    Anywhere
        [ 3] 3306/tcp                   ALLOW IN    10.0.0.0/8
        [ 4] 22/tcp (v6)                ALLOW IN    Anywhere (v6)
        [ 5] 8080/tcp (v6)              ALLOW IN    Anywhere (v6)
        TXT;

        $plan = FirewallPlan::removals($policy, $numbered);

        $this->assertSame([
            'asroot ufw --force delete 5 >/dev/null',
            'asroot ufw --force delete 3 >/dev/null',
            'asroot ufw --force delete 2 >/dev/null',
        ], $plan->commands);
        // For people: top to bottom, IPv4 and IPv6 copies told apart, no repeated "remove".
        $this->assertSame([
            '8080/tcp from anywhere (IPv4)',
            '3306/tcp from 10.0.0.0/8 (IPv4)',
            '8080/tcp from anywhere (IPv6)',
        ], $plan->summary);

        $loose = FirewallPolicy::fromConfig(['rules' => [['port' => 22, 'from' => ['any']]], 'strict' => false]);
        $this->assertSame([], FirewallPlan::removals($loose, $numbered)->commands, 'not strict: keep extra rules');
    }

    public function test_php_packages_from_extensions(): void
    {
        $server = $this->server(config: [
            'standards.php.extensions' => ['bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'intl', 'mbstring', 'openssl', 'pdo', 'pdo_mysql', 'tokenizer', 'xml', 'zip'],
            'standards.php_packages' => ['php-sqlite3', 'php-redis'],
        ]);

        $this->assertSame(
            ['php-bcmath', 'php-curl', 'php-xml', 'php-intl', 'php-mbstring', 'php-mysql', 'php-zip', 'php-sqlite3', 'php-redis'],
            Provision::phpPackages($server),
        );
    }

    public function test_service_patterns(): void
    {
        $check = new Services;
        $server = $this->server(config: ['standards.services' => ['nginx', 'php*-fpm']]);

        $this->assertStringContainsString("'php*-fpm'", $check->command($server));
        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("nginx=active\nphp*-fpm=active"))->status);
        $this->assertSame('php*-fpm is not found', $check->evaluate($server, new Output("nginx=active\nphp*-fpm="))->message);
    }

    public function test_scripts_are_valid_bash(): void
    {
        $laravel = $this->server(['path' => '/var/www/app'], ['standards.node' => '22']);
        $python = $this->server(['role' => 'python', 'path' => '/home/pi/app']);

        foreach ([
            Provision::inspect(), Provision::base(), Provision::base(false), Provision::laravel($laravel),
            Provision::laravel($this->server()), Provision::python($python), Provision::python($this->server(['role' => 'python'])),
            Provision::firewallStatus(), Provision::firewallOff(), Provision::commands(['asroot true'], 'done'),
            (new Services)->command($laravel),
        ] as $script) {
            $file = tempnam(sys_get_temp_dir(), 'sk');
            file_put_contents($file, $script);
            exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
            unlink($file);
            $this->assertSame(0, $code, implode("\n", $out)."\n".$script);
        }
    }
}
