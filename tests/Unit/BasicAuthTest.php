<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Checks\BasicAuthCheck;
use PaulBonnette\ServerKit\Health\Checks\HttpOk;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Links\Crawler;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\BasicAuth;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class BasicAuthTest extends TestCase
{
    private function site(array $entry = [], array $config = []): Server
    {
        return $this->server($entry + ['url' => 'staging.example.com', 'source' => 'git@github.com:you/shop.git', 'basic_auth' => 'friend:correct-horse-battery'], $config);
    }

    private function nginx(array $entry = [], array $config = []): Server
    {
        return $this->site($entry + ['type' => 'laravel-nginx', 'dns' => 'cloudflare', 'dns_token' => str_repeat('a', 40)], $config);
    }

    private function bashOk(string $script): void
    {
        $p = new Process(['bash', '-n'], input: $script);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
    }

    public function test_the_hash_is_bcrypt_that_checks_out_and_is_the_same_every_time(): void
    {
        $server = $this->site();
        $hash = BasicAuth::hash($server);
        $this->assertMatchesRegularExpression('/^\$2a\$10\$[.\/A-Za-z0-9]{53}$/', $hash);
        $this->assertSame($hash, BasicAuth::hash($server), 'setup finds nothing to change the second time');
        $this->assertTrue(password_verify('correct-horse-battery', $hash));
        $this->assertFalse(password_verify('correct-horse-batterx', $hash));
        $this->assertNotSame($hash, BasicAuth::hash($this->site(['basic_auth' => 'friend:another-password'])));
    }

    public function test_caddy_gets_the_hash_and_never_the_password(): void
    {
        $script = Provision::caddy($this->site());
        $this->bashOk($script);
        $this->assertStringContainsString("\tbasicauth {\n", $script);
        $this->assertStringContainsString('friend '.BasicAuth::hash($this->site()), $script);
        $this->assertStringNotContainsString('correct-horse-battery', $script);
    }

    public function test_no_password_no_lines(): void
    {
        $plain = $this->site(['basic_auth' => null]);
        $this->assertStringNotContainsString('basic_auth', Provision::caddy($plain));
        $nginx = Provision::nginx($this->nginx(['basic_auth' => null]));
        $this->assertStringNotContainsString('auth_basic', $nginx);
        $this->assertStringContainsString('the site no longer asks for a password', $nginx, 'a password taken out of .env comes off the server');
    }

    public function test_open_paths_are_left_out_of_the_password(): void
    {
        $config = ['app.basic_auth_open' => ['/up', '/webhooks/*']];
        $caddy = BasicAuth::caddy($this->site([], $config));
        $this->assertStringContainsString('not path /up /webhooks/*', $caddy);
        $this->assertStringContainsString('basicauth @sk_protected {', $caddy);

        $map = BasicAuth::nginxMap($this->nginx([], $config));
        $this->assertStringContainsString('map $request_uri $sk_auth_', $map);
        $this->assertStringContainsString('default "Restricted";', $map);
        $this->assertStringContainsString('"~^\/up(\?|$)" off;', $map);
        $this->assertStringContainsString('"~^\/webhooks\/" off;', $map);
    }

    public function test_nginx_keeps_the_hash_in_a_file_only_nginx_can_read(): void
    {
        $server = $this->nginx();
        $script = Provision::nginx($server);
        $this->bashOk($script);
        $this->assertStringContainsString('auth_basic $sk_auth_', $script);
        $this->assertStringContainsString('auth_basic_user_file /etc/nginx/server-kit-'.$server->name.'.htpasswd;', $script);
        $this->assertStringContainsString('640 root:www-data', $script);
        $this->assertStringContainsString('friend:'.BasicAuth::hash($server), $script);
        $this->assertStringNotContainsString('correct-horse-battery', $script);
    }

    public function test_bad_settings_are_explained_with_the_fix(): void
    {
        foreach ([
            ['nocolon', 'must be user:password'],
            ['bad user:long-enough-password', 'letters, digits'],
            ['friend:short', 'shorter than 8 characters'],
        ] as [$value, $says]) {
            $problem = BasicAuth::problem($this->site(['basic_auth' => $value]));
            $this->assertStringContainsString($says, (string) $problem, $value);
            $this->assertStringContainsString('composer server edit', (string) $problem);
        }
        $this->assertNull(BasicAuth::problem($this->site()));
        $this->assertNull(BasicAuth::problem($this->site(['basic_auth' => null])));
        $this->assertStringContainsString("'up'", (string) BasicAuth::problem($this->site([], ['app.basic_auth_open' => ['up']])));
        $this->assertStringContainsString("'/a*b'", (string) BasicAuth::problem($this->site([], ['app.basic_auth_open' => ['/a*b']])));
        $this->assertSame('', BasicAuth::caddy($this->site(['basic_auth' => 'friend:short'])), 'a bad setting writes nothing');
    }

    public function test_requests_to_the_site_carry_the_password(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        BasicAuth::apply(Http::timeout(5), $this->site())->get('https://staging.example.com/');
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('friend:correct-horse-battery')));

        Http::fake(['*' => Http::response('ok')]);
        BasicAuth::apply(Http::timeout(5), $this->site(['basic_auth' => null]))->get('https://staging.example.com/');
        Http::assertSent(fn ($r) => ! $r->hasHeader('Authorization'));
    }

    public function test_the_check_wants_a_refusal_without_the_password_and_a_welcome_with_it(): void
    {
        $check = new BasicAuthCheck;
        $server = $this->site();
        $this->assertTrue($check->applies($server));
        $this->assertFalse($check->applies($this->site(['basic_auth' => null])));

        $codes = [0, 0];
        Http::fake(['*' => function ($r) use (&$codes) {
            return Http::response('', $r->hasHeader('Authorization') ? $codes[1] : $codes[0]);
        }]);
        $answer = function (int $without, int $with) use (&$codes) {
            $codes = [$without, $with];
        };

        $answer(401, 200);
        $this->assertSame(Status::Ok, $check->evaluate($server, null)->status);

        $answer(200, 200);
        $open = $check->evaluate($server, null);
        $this->assertSame(Status::Fail, $open->status);
        $this->assertStringContainsString('anyone can open', $open->message);
        $this->assertStringContainsString('composer server setup', (string) $open->hint);

        $answer(401, 401);
        $wrong = $check->evaluate($server, null);
        $this->assertSame(Status::Fail, $wrong->status);
        $this->assertStringContainsString('not the one the server asks for', $wrong->message);
    }

    public function test_the_other_checks_still_pass_behind_the_password(): void
    {
        Http::fake(['*' => fn ($r) => Http::response('', $r->hasHeader('Authorization') ? 200 : 401)]);
        $server = $this->site([], ['app.http_path' => '/up']);
        $this->assertSame(Status::Ok, (new HttpOk)->evaluate($server, null)->status);
    }

    public function test_links_sends_the_password_to_the_site_and_nowhere_else(): void
    {
        Http::fake(['*' => Http::response('<a href="https://other.example.org/x">x</a>', 200, ['Content-Type' => 'text/html'])]);
        (new Crawler('https://staging.example.com', true, 3, auth: ['friend', 'correct-horse-battery']))->crawl();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'staging.example.com') && $r->hasHeader('Authorization'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'other.example.org') && ! $r->hasHeader('Authorization'));
    }

    public function test_it_is_set_and_hidden_through_edit(): void
    {
        $this->assertStringContainsString("'basic-auth'", (string) file_get_contents(__DIR__.'/../../src/Console/EditCommand.php'));
    }
}
