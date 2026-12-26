<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Dotenv\Dotenv;
use PaulBonnette\ServerKit\Console\EnvFile;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Setup\Reach;
use PHPUnit\Framework\TestCase;

class ReachTest extends TestCase
{
    public function test_a_domain_pointing_only_at_private_addresses_defaults_to_the_private_network(): void
    {
        $this->assertSame('private', Reach::defaultFor(['10.1.2.5']));
        $this->assertSame('private', Reach::defaultFor(['192.168.1.20', '100.64.0.9']));
        $this->assertSame('internet', Reach::defaultFor(['203.0.113.9']));
        $this->assertSame('internet', Reach::defaultFor(['10.0.0.5', '203.0.113.9']), 'one public address: the internet can reach it');
        $this->assertSame('internet', Reach::defaultFor([]), 'no record yet');
        $this->assertSame('internet', Reach::defaultFor(null), 'could not look it up');
        $this->assertFalse(Dns::onlyPrivate([]));
    }

    public function test_the_steps_say_what_to_set_where_and_the_token_is_checked_for_its_shape(): void
    {
        $steps = implode("\n", Reach::cloudflareSteps('shop.example.com', '10.1.2.5'));
        $this->assertStringContainsString('A record  shop.example.com → 10.1.2.5', $steps);
        $this->assertStringContainsString('DNS only (grey cloud)', $steps);
        $this->assertStringContainsString('Edit zone DNS', $steps);
        $this->assertStringContainsString('Specific zone → shop.example.com', $steps);

        $this->assertTrue(Reach::tokenLooksRight(str_repeat('aB3_-', 8)));
        $this->assertFalse(Reach::tokenLooksRight('short'));
        $this->assertFalse(Reach::tokenLooksRight(str_repeat('a', 30).' x'));
        $this->assertFalse(Reach::tokenLooksRight('"'.str_repeat('a', 30).'"'));
    }

    public function test_the_deploy_hint_names_the_command_and_the_two_env_lines(): void
    {
        $hint = implode("\n", Reach::behindFirewallHint('shop'));
        $this->assertStringContainsString('composer server deploy shop', $hint);
        $this->assertStringContainsString('SERVER_KIT_n_DNS=cloudflare', $hint);
        $this->assertStringContainsString('SERVER_KIT_n_DNS_TOKEN', $hint);
    }

    public function test_the_two_env_lines_are_added_to_the_servers_entry(): void
    {
        $env = "SERVER_KIT_1_ALIAS=shop\nSERVER_KIT_1_HOST=10.1.2.5\nSERVER_KIT_2_ALIAS=other\nSERVER_KIT_2_HOST=203.0.113.9\n";
        $env = EnvFile::setServerValue($env, 'other', 'DNS', 'cloudflare');
        $env = EnvFile::setServerValue((string) $env, 'other', 'DNS_TOKEN', str_repeat('a', 40));

        $values = Dotenv::parse((string) $env);
        $this->assertSame('cloudflare', $values['SERVER_KIT_2_DNS']);
        $this->assertSame(str_repeat('a', 40), $values['SERVER_KIT_2_DNS_TOKEN']);
        $this->assertArrayNotHasKey('SERVER_KIT_1_DNS', $values, 'only the server asked about');
        $this->assertSame(2, EnvFile::serverIndex((string) $env, 'other'));
    }
}
