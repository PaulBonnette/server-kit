<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;

class ReachProblemTest extends TestCase
{
    protected function tearDown(): void
    {
        Dns::$resolver = null;
        parent::tearDown();
    }

    private function problem(array $entry, ?array $addresses, array $config = []): ?string
    {
        Dns::$resolver = fn () => $addresses;

        return Provision::reachProblem($this->server($entry + ['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git'], $config));
    }

    public function test_a_domain_that_points_inside_the_network_without_a_dns_provider_is_stopped_with_the_fix(): void
    {
        $says = (string) $this->problem([], ['10.1.2.5']);

        $this->assertStringContainsString('shop.example.com points at a private address (10.1.2.5)', $says);
        $this->assertStringContainsString("Let's Encrypt can't reach", $says);
        $this->assertStringContainsString("SERVER_KIT_n_DNS isn't set in .env", $says);
        $this->assertStringContainsString('composer server deploy web and answer the question about the certificate', $says);
        $this->assertStringContainsString('--url=http://shop.example.com:80', $says);
    }

    public function test_everything_else_goes_on(): void
    {
        $this->assertNull($this->problem([], ['203.0.113.9']), 'a public address');
        $this->assertNull($this->problem([], ['10.1.2.5', '203.0.113.9']), 'one public address');
        $this->assertNull($this->problem([], null), 'DNS could not be read');
        $this->assertNull($this->problem([], []), 'no record yet');
        $this->assertNull($this->problem(['url' => 'http://shop.example.com:80'], ['10.1.2.5']), 'plain http needs no certificate');
        $this->assertNull($this->problem(['dns' => 'cloudflare', 'dns_token' => str_repeat('a', 40)], ['10.1.2.5']), 'its certificate comes through DNS');
        $this->assertNull($this->problem([], ['10.1.2.5'], ['app.dns_check' => false]), 'the check is switched off for this server');
        $this->assertNull($this->problem(['dns' => 'none'], ['10.1.2.5']), 'decide later is an answer: no warning');
        $this->assertNull($this->problem(['dns' => 'manual'], ['10.1.2.5']), 'manual is an answer too');
    }
}
