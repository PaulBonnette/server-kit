<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Deploy\SiteCheck;
use PaulBonnette\ServerKit\Health\Checks\Caddy;
use PaulBonnette\ServerKit\Health\Checks\DnsToken;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** A certificate through the DNS provider (SERVER_KIT_n_DNS=cloudflare): for servers a firewall keeps Let's Encrypt out of. */
class DnsChallengeTest extends TestCase
{
    private const TOKEN = 'abcdefghijklmnopqrstuvwxyz0123456789ABCD';

    protected function tearDown(): void
    {
        Dns::$resolver = null;
        parent::tearDown();
    }

    private function cloudflare(array $entry = []): Server
    {
        return $this->server($entry + ['url' => 'https://app.example.com', 'source' => 'git@github.com:you/app.git', 'dns' => 'cloudflare', 'dns_token' => self::TOKEN]);
    }

    private function bashOk(string $script): void
    {
        $file = tempnam(sys_get_temp_dir(), 'sk-dns-');
        file_put_contents($file, $script);
        $check = new Process(['bash', '-n', $file]);
        $check->run();
        unlink($file);
        $this->assertTrue($check->isSuccessful(), $check->getErrorOutput());
    }

    public function test_env_lines_set_the_provider_and_its_token(): void
    {
        $found = ServerList::fromEnv(['SERVER_KIT_1_HOST' => '203.0.113.9', 'SERVER_KIT_1_USER' => 'deploy', 'SERVER_KIT_1_DNS' => 'Cloudflare', 'SERVER_KIT_1_DNS_TOKEN' => self::TOKEN]);
        $this->assertSame(['host' => '203.0.113.9', 'user' => 'deploy', 'dns' => 'Cloudflare', 'dns_token' => self::TOKEN], $found['server1']);

        $server = $this->cloudflare();
        $this->assertSame('cloudflare', Provision::dnsChallenge($server));
        $this->assertNull(Provision::dnsChallenge($this->server()));
        $this->assertNull(Provision::dnsProblem($server));
    }

    public function test_a_wrong_or_half_set_provider_is_explained_with_the_command_that_fixes_it(): void
    {
        $this->assertStringContainsString('composer server edit web --dns=cloudflare', Provision::dnsProblem($this->server(['dns_token' => self::TOKEN])));
        $this->assertStringContainsString("isn't supported", Provision::dnsProblem($this->server(['dns' => 'namecheap', 'dns_token' => self::TOKEN])));
        $this->assertStringContainsString('composer server edit web --dns=-', Provision::dnsProblem($this->server(['dns' => 'namecheap', 'dns_token' => self::TOKEN])));
        $this->assertStringContainsString('Zone → DNS → Edit', Provision::dnsProblem($this->server(['dns' => 'cloudflare'])));
        $this->assertStringContainsString('--dns-token=THE_TOKEN', Provision::dnsProblem($this->server(['dns' => 'cloudflare'])));
        $this->assertStringContainsString("doesn't look like one", Provision::dnsProblem($this->server(['dns' => 'cloudflare', 'dns_token' => 'a b; rm -rf /'])));

        $other = ['web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'url' => 'https://a.example.com', 'source' => 'git@github.com:you/a.git', 'dns' => 'cloudflare', 'dns_token' => self::TOKEN],
            'blog' => ['host' => '203.0.113.9', 'user' => 'deploy', 'url' => 'https://b.example.org', 'source' => 'git@github.com:you/b.git', 'dns' => 'cloudflare', 'dns_token' => strrev(self::TOKEN)]];
        $base = require __DIR__.'/../../config/server-kit.php';
        $base['servers'] = $other;
        $all = (new ServerRepository($base))->all();
        $this->assertStringContainsString('different DNS tokens', Provision::hostProblem($all['web'], $all));
    }

    public function test_a_server_with_a_dns_provider_needs_no_port_443_check_or_443_app(): void
    {
        // :4430 and nothing on 443 is refused for Let's Encrypt over 443, but fine when the certificate comes through DNS.
        $plain = $this->server(['url' => 'https://app.example.com:4430', 'source' => 'git@github.com:you/app.git']);
        $this->assertStringContainsString('No app on', (string) Provision::hostProblem($plain, ['web' => $plain]));
        $dns = $this->cloudflare(['url' => 'https://app.example.com:4430']);
        $this->assertNull(Provision::hostProblem($dns, ['web' => $dns]));
    }

    public function test_caddy_gets_its_certificate_through_the_provider_and_keeps_the_token_private(): void
    {
        Dns::$resolver = fn () => ['192.168.1.50'];   // the domain points at a LAN address: only the DNS challenge can serve it
        $script = Provision::caddy($this->cloudflare());
        $flat = str_replace("\t", '', $script);

        $this->assertStringContainsString("(tls-cloudflare) {\ntls {\ndns cloudflare {env.CLOUDFLARE_API_TOKEN}\nresolvers 1.1.1.1 1.0.0.1", $flat);
        $this->assertStringContainsString("app.example.com {\nroot *", $flat, 'the domain is served although it points at a LAN address');
        $this->assertStringContainsString("import tls-cloudflare\n", $flat);
        $this->assertStringNotContainsString("import tls-443\n}", $flat, 'the site does not use the port 443 challenge');
        $this->assertStringNotContainsString('left out of Caddy', $script);
        $this->assertStringContainsString('caddyserver.com/api/download?os=linux&arch=$arch&p=github.com/caddy-dns/cloudflare', $script);
        $this->assertStringContainsString('dpkg-divert --divert /usr/bin/caddy.default --rename /usr/bin/caddy', $script, "apt upgrade can't put Debian's Caddy back");
        $this->assertStringContainsString('EnvironmentFile=-/etc/caddy/dns.env', $script);
        $this->assertStringContainsString('install -m 640 -o root -g caddy', $script, 'only root and Caddy read the token');
        $this->assertStringContainsString("certificate from Let's Encrypt through Cloudflare's DNS", $script);

        // The token is written to its file and nowhere else: never echoed.
        $this->assertSame(1, substr_count($script, self::TOKEN));
        $this->bashOk($script);
    }

    public function test_without_a_provider_nothing_changes_except_the_token_cleanup(): void
    {
        Dns::$resolver = fn () => ['192.168.1.50'];
        $script = Provision::caddy($this->server(['url' => 'https://app.example.com', 'source' => 'git@github.com:you/app.git']));

        $this->assertStringNotContainsString('caddyserver.com/api/download', $script);
        $this->assertStringContainsString('left out of Caddy until it points here', $script, 'a domain pointing at a LAN address still waits for DNS');
        $this->assertStringContainsString('rm -f /etc/caddy/dns.env', $script, "a token nobody uses any more doesn't stay on the server");
        $this->bashOk($script);
        // Both ways, the main Caddyfile is the same, so apps with different settings on one server don't undo each other.
        $this->assertStringContainsString('(tls-cloudflare)', $script);
    }

    public function test_health_says_what_is_missing_on_the_server(): void
    {
        $check = new Caddy;
        $server = $this->cloudflare();
        $base = "installed=yes\nstate=active\nrestart=on-failure\nnow=1000\nsite_app.example.com=yes\nexpires_app.example.com=".(1000 + 60 * 86400)."\nerrors_app.example.com=0\n";

        $good = $check->evaluate($server, new Output($base."dns_module=1\ndns_token=1\ndns_mode=640 root:caddy\ncaddy_version=2.10.0\ndefault_version=2.6.2"));
        $this->assertSame(Status::Ok, $good->status);

        $noPlugin = $check->evaluate($server, new Output($base."dns_module=0\ndns_token=1\ndns_mode=640 root:caddy"));
        $this->assertSame(Status::Fail, $noPlugin->status);
        $this->assertStringContainsString('no Cloudflare plugin', $noPlugin->message);
        $this->assertStringContainsString('composer server setup', (string) $noPlugin->hint);

        $noToken = $check->evaluate($server, new Output($base."dns_module=1\ndns_token=0"));
        $this->assertStringContainsString('token is missing', $noToken->message);

        $open = $check->evaluate($server, new Output($base."dns_module=1\ndns_token=1\ndns_mode=644 root:root"));
        $this->assertSame(Status::Warn, $open->status);

        $old = $check->evaluate($server, new Output($base."dns_module=1\ndns_token=1\ndns_mode=640 root:caddy\ncaddy_version=2.6.2\ndefault_version=2.10.0"));
        $this->assertSame(Status::Warn, $old->status);
        $this->assertStringContainsString("Debian's Caddy is 2.10.0", $old->message);

        $failing = $check->evaluate($server, new Output(str_replace('errors_app.example.com=0', "errors_app.example.com=3\nlast_error_app.example.com=Authentication error", $base)."dns_module=1\ndns_token=1\ndns_mode=640 root:caddy"));
        $this->assertStringContainsString('through Cloudflare', (string) $failing->hint);
    }

    public function test_health_asks_cloudflare_whether_the_token_reaches_the_domains_zone(): void
    {
        $check = new DnsToken;
        $server = $this->cloudflare();
        $this->assertTrue($check->applies($server));
        $this->assertFalse($check->applies($this->server(['url' => 'https://app.example.com'])));
        $this->assertStringNotContainsString(self::TOKEN, (string) $check->command($server), 'the token is read on the server, never sent from here');
        $this->bashOk((string) $check->command($server));

        $ok = $check->evaluate($server, new Output("success=1\nzones=example.com,other.org,\nerror=\ncurl="));
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertStringContainsString('reaches example.com', $ok->message);

        $elsewhere = $check->evaluate($server, new Output("success=1\nzones=other.org,\nerror=\ncurl="));
        $this->assertSame(Status::Fail, $elsewhere->status);
        $this->assertStringContainsString('no zone for app.example.com', $elsewhere->message);

        $revoked = $check->evaluate($server, new Output("success=0\nzones=\nerror=Invalid API Token\ncurl="));
        $this->assertStringContainsString("doesn't accept the token: Invalid API Token", $revoked->message);

        $this->assertSame(Status::Fail, $check->evaluate($server, new Output('token=missing'))->status);
        $this->assertSame(Status::Warn, $check->evaluate($server, new Output("success=0\ncurl=curl: (6) Could not resolve host"))->status);
    }

    public function test_deploy_explains_why_the_provider_refused(): void
    {
        $line = fn (string $error) => json_encode(['msg' => 'could not get certificate', 'error' => $error, 'ts' => 1000]);

        [$state, $why] = SiteCheck::certificate([$line('adding DNS record: Authentication error (10000)')]);
        $this->assertSame('failed', $state);
        $this->assertStringContainsString('refused the token', $why);

        [, $why] = SiteCheck::certificate([$line('DNS problem: NXDOMAIN looking up TXT for _acme-challenge.app.example.com')]);
        $this->assertStringContainsString('challenge record', $why);
    }
}
