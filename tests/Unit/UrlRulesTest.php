<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What SERVER_KIT_n_URL means. https:// and :443 are implied; http:// is plain; two ports are "unencrypted forwards to encrypted". */
class UrlRulesTest extends TestCase
{
    private function site(string $url): Server
    {
        return $this->server(['url' => $url, 'source' => 'git@github.com:you/shop.git']);
    }

    /** The site block that starts at $start, up to its closing brace. */
    private function block(string $script, string $start): string
    {
        $i = strpos($script, $start);
        $this->assertNotFalse($i, "no site block {$start}");

        return substr($script, $i, strpos($script, "\n}\n", $i) - $i);
    }

    public function test_http_with_a_port_is_unencrypted_on_that_port(): void
    {
        $s = $this->site('http://test.com:55');
        $this->assertTrue(Provision::isPlain($s));
        $this->assertSame(55, Provision::sitePort($s));
        $this->assertFalse((bool) $s->setting('app.http_redirect'), 'nothing forwards: port 80 is closed');
        $block = $this->block(Provision::caddy($s), 'http://test.com:55 {');
        $this->assertStringNotContainsString('import tls', $block, 'no certificate');
        $this->assertStringContainsString('php_fastcgi', $block, 'it serves the app');
    }

    public function test_https_with_a_port_is_encrypted_on_that_port(): void
    {
        $s = $this->site('https://test.com:4323');
        $this->assertFalse(Provision::isPlain($s));
        $this->assertSame(4323, Provision::sitePort($s));
        $this->assertSame('https://test.com:4323', $s->url);
        $block = $this->block(Provision::caddy($s), "\ntest.com:4323 {");
        $this->assertStringContainsString('import tls-443', $block);
    }

    public function test_a_domain_with_a_port_and_no_scheme_is_encrypted_on_that_port(): void
    {
        $s = $this->site('test.com:3243');
        $this->assertFalse(Provision::isPlain($s));
        $this->assertSame(3243, Provision::sitePort($s));
        $this->assertSame('https://test.com:3243', $s->url);
    }

    public function test_a_domain_alone_is_https_on_443_and_port_80_stays_closed(): void
    {
        $s = $this->site('test.com');
        $this->assertSame('https://test.com', $s->url);
        $this->assertSame(443, Provision::sitePort($s));
        $this->assertFalse((bool) $s->setting('app.http_redirect'));
        $ports = array_column($s->setting('firewall.rules'), 'port');
        $this->assertNotContains('80', $ports);
        $this->assertStringNotContainsString("\nhttp://test.com {", Provision::caddy($s), 'nothing answers on port 80');
    }

    public function test_http_without_a_port_is_plain_on_80(): void
    {
        $s = $this->site('http://test.com');
        $this->assertTrue(Provision::isPlain($s));
        $this->assertSame(80, Provision::sitePort($s));
    }

    #[DataProvider('forwarders')]
    public function test_two_ports_are_an_unencrypted_one_that_forwards_to_the_encrypted_one(string $url, int $from, int $to): void
    {
        $s = $this->site($url);
        $this->assertFalse(Provision::isPlain($s), 'the site itself is encrypted');
        $this->assertSame($to, Provision::sitePort($s));
        $this->assertTrue((bool) $s->setting('app.http_redirect'));
        $this->assertSame($from, (int) $s->setting('app.redirect_port'));
        $this->assertContains((string) $from, array_column($s->setting('firewall.rules'), 'port'), 'the forwarding port is open');

        $caddy = Provision::caddy($s);
        $at = $from === 80 ? '' : ":{$from}";
        $target = $to === 443 ? '' : ":{$to}";
        $this->assertStringContainsString("http://test.com{$at} {", $caddy);
        $this->assertStringContainsString("redir https://test.com{$target}{uri} permanent", $caddy);
    }

    public static function forwarders(): array
    {
        return [
            'https://test.com:80,443' => ['https://test.com:80,443', 80, 443],
            'http://test.com:80,443' => ['http://test.com:80,443', 80, 443],
            'test.com:80,443' => ['test.com:80,443', 80, 443],
            'https://test.com:70,500' => ['https://test.com:70,500', 70, 500],
        ];
    }

    #[DataProvider('invalid')]
    public function test_these_fail_when_the_env_is_read_naming_the_server_and_the_fix(string $url, string $says): void
    {
        config(['server-kit.servers' => ['x' => ['host' => '192.0.2.1', 'user' => 'deploy', 'url' => $url, 'source' => 'git@github.com:you/shop.git']]]);
        try {
            (new ServerRepository((array) config('server-kit')))->find('x');
            $this->fail("{$url} was accepted");
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("Server 'x'", $e->getMessage());
            $this->assertStringContainsString($says, $e->getMessage());
            $this->assertStringContainsString('SERVER_KIT_n_URL', $e->getMessage());
        }
    }

    public static function invalid(): array
    {
        return [
            'https on 80' => ['https://test.com:80', "port 80 can't have a certificate"],
            'bare on 80' => ['test.com:80', "port 80 can't have a certificate"],
            'http on 443' => ['http://test.com:443', 'port 443 is for https'],
            'encrypted 80 second' => ['test.com:443,80', 'the first is unencrypted'],
            'same twice' => ['test.com:80,80', 'same port twice'],
            'three ports' => ['test.com:80,443,8080', "isn't a web address"],
            'out of range' => ['test.com:70000', 'a port is 1 to 65535'],
        ];
    }
}
