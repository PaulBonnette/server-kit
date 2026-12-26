<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\Caddy;
use PaulBonnette\ServerKit\Health\Checks\Nginx;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class NginxTest extends TestCase
{
    private function nginxServer(array $entry = []): Server
    {
        return $this->server($entry + ['type' => 'laravel-nginx', 'url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git', 'dns' => 'cloudflare', 'dns_token' => str_repeat('a', 40)]);
    }

    private function bashOk(string $script, string $label): void
    {
        $process = new Process(['bash', '-n'], input: $script);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $label.': '.$process->getErrorOutput());
    }

    public function test_the_type_is_supported_and_picks_nginx(): void
    {
        $server = $this->nginxServer();
        $this->assertTrue($server->supported);
        $this->assertSame('nginx', Provision::webServer($server));
        $this->assertSame([], array_values(array_filter((array) $server->setting('firewall.rules', []), fn ($r) => (string) $r['port'] === '80')), 'port 80 stays closed');
    }

    public function test_the_nginx_script_is_valid_and_https_only(): void
    {
        foreach ([false, true] as $switch) {
            $script = Provision::nginx($this->nginxServer(), $switch);
            $this->bashOk($script, 'switch='.var_export($switch, true));
            $this->assertStringContainsString('certbot certonly', $script);
            $this->assertStringContainsString('--dns-cloudflare-credentials', $script);
            $this->assertStringContainsString('listen 443 ssl;', $script);
            $this->assertStringNotContainsString('listen 80', $script);
            $this->assertStringContainsString('nginx -t', $script);
            $this->assertStringContainsString('location ~ \.php$ { return 404; }', $script);
            $this->assertStringContainsString('/etc/letsencrypt/live/shop.example.com/fullchain.pem', $script);
        }
    }

    public function test_the_token_goes_to_a_private_file_and_nowhere_else(): void
    {
        $script = Provision::nginx($this->nginxServer());
        $this->assertStringContainsString('600 root:root', $script);
        $this->assertSame(1, substr_count($script, str_repeat('a', 40)));
    }

    public function test_the_other_web_server_stops_the_script_unless_the_switch_was_agreed(): void
    {
        $plain = Provision::nginx($this->nginxServer(), false);
        $this->assertStringContainsString('runs Caddy, but its type (laravel-nginx) is a nginx server', $plain);
        $this->assertStringContainsString('composer server setup web', $plain);
        $this->assertStringContainsString('--type=laravel-caddy', $plain);
        $this->assertStringNotContainsString('apt-get remove', $plain);
        $this->assertStringNotContainsString('policy-rc.d', $plain);

        $switch = Provision::nginx($this->nginxServer(), true);
        $this->assertStringContainsString('policy-rc.d', $switch);
        $this->assertStringContainsString('apt_get remove caddy', $switch);
        $this->assertStringNotContainsString('purge', str_replace('sudo apt-get purge caddy', '', $switch));
        $this->assertStringContainsString('Its settings stay in /etc/caddy', $switch);
        $this->assertStringContainsString('dpkg-divert --remove --rename /usr/bin/caddy', $switch);
        // The old server is only removed after the new config passed its test.
        $this->assertLessThan(strpos($switch, 'apt_get remove caddy'), strpos($switch, 'nginx -t'));
    }

    public function test_caddy_can_be_switched_back_to_from_nginx(): void
    {
        $server = $this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']);
        $plain = Provision::caddy($server, false);
        $this->assertStringContainsString('runs nginx, but its type (laravel-caddy) is a Caddy server', $plain);
        $switch = Provision::caddy($server, true);
        $this->assertStringContainsString('apt_get remove nginx', $switch);
        $this->assertStringContainsString('Its settings stay in /etc/nginx', $switch);
        $this->assertStringContainsString('certbot.timer', $switch);
        $this->bashOk($plain, 'caddy');
        $this->bashOk($switch, 'caddy switch');
        $this->bashOk(Provision::webServers(), 'webServers');
    }

    public function test_nginx_without_a_dns_provider_is_explained(): void
    {
        $server = $this->nginxServer(['dns' => '', 'dns_token' => '']);
        $problem = Provision::hostProblem($server, ['web' => $server]);
        $this->assertStringContainsString('gets certificates only through a DNS provider', (string) $problem);
        $this->assertStringContainsString('--dns=cloudflare', (string) $problem);
        $this->assertStringContainsString('error=', Provision::nginx($server));
    }

    public function test_nginx_serves_port_443_only(): void
    {
        $server = $this->nginxServer(['url' => 'shop.example.com:8443']);
        $this->assertStringContainsString('serves port 443 only', (string) Provision::hostProblem($server, ['web' => $server]));
    }

    public function test_a_server_with_no_domain_yet_just_runs_nginx(): void
    {
        $script = Provision::nginx($this->nginxServer(['url' => '']));
        $this->bashOk($script, 'idle');
        $this->assertStringContainsString('serving nothing yet', $script);
        $this->assertStringNotContainsString('certbot certonly', $script);
    }

    public function test_the_health_check_reads_nginx(): void
    {
        $server = $this->nginxServer();
        $check = new Nginx;
        $this->assertTrue($check->applies($server));
        $this->assertFalse($check->applies($this->server()));
        $this->bashOk((string) $check->command($server), 'health command');

        $now = time();
        $good = new Output(implode("\n", ['state=active', 'restart=on-failure', "now={$now}", 'test=ok', 'other=no', 'site=1', 'expires='.($now + 60 * 86400), 'timer=active', 'cred_mode=600 root:root', 'renew_errors=0']));
        $result = $check->evaluate($server, $good);
        $this->assertSame(Status::Ok, $result->status);
        $this->assertStringContainsString('60 days left', $result->message);

        $bad = new Output(implode("\n", ['state=active', 'restart=on-failure', "now={$now}", 'test=nginx: [emerg] unknown directive "x"', 'other=active', 'site=0', 'expires=0', 'timer=inactive', 'cred_mode=644 root:root', 'renew_errors=0']));
        $result = $check->evaluate($server, $bad);
        $this->assertSame(Status::Fail, $result->status);
        foreach (['Caddy is running too', "doesn't pass its test", 'no certificate for shop.example.com', "renewal timer isn't running"] as $text) {
            $this->assertStringContainsString($text, $result->message);
        }

        $soon = new Output(implode("\n", ['state=active', 'restart=on-failure', "now={$now}", 'test=ok', 'other=no', 'site=1', 'expires='.($now + 5 * 86400), 'timer=active', 'cred_mode=600 root:root', 'renew_errors=2', 'last_error=Failed to renew']));
        $this->assertSame(Status::Fail, $check->evaluate($server, $soon)->status);

        $down = $check->evaluate($server, new Output("state=failed\n"));
        $this->assertSame(Status::Fail, $down->status);
        $this->assertStringContainsString('-- sudo systemctl restart nginx', (string) $down->hint);
    }

    public function test_a_caddy_server_reports_nginx_running_beside_it(): void
    {
        $server = $this->server(['url' => 'shop.example.com']);
        $result = (new Caddy)->evaluate($server, new Output("state=active\nrestart=on-failure\nother=active\nnow=".time()));
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('nginx is running too', $result->message);
    }

    public function test_the_nginx_mainline_recipe_is_refused_on_a_caddy_server(): void
    {
        $server = $this->server(['url' => 'shop.example.com', 'software' => 'nginx-mainline']);
        $this->assertStringContainsString('both want port 443', (string) Provision::hostProblem($server, ['web' => $server]));
        $nginx = $this->nginxServer(['software' => 'nginx-mainline']);
        $this->assertNull(Provision::hostProblem($nginx, ['web' => $nginx]));
    }
}
