<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PaulBonnette\ServerKit\Console\ProbesCommand;
use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Probes;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Links\PageLinks;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** The attack list: who decides what is on it, that it is never served, and that attempts are counted. */
class ProbesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-probes-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir("{$this->dir}/config", 0777, true);
        config(['server-kit.project' => $this->dir]);
        config(['server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'url' => 'https://example.com']]]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function site()
    {
        return $this->server(['url' => 'https://example.com']);
    }

    private function decided(array $decisions): void
    {
        file_put_contents("{$this->dir}/config/server-kit-probes.json", json_encode($decisions));
    }

    /** What the check's script prints for this log. */
    private function readLog(string $command, array $entries): string
    {
        if ((new Process(['python3', '--version']))->run() !== 0) {
            $this->markTestSkipped('no python3');
        }
        file_put_contents("{$this->dir}/access.log", implode("\n", $entries)."\n");
        $process = Process::fromShellCommandline("asroot() { \"\$@\"; }\n".str_replace(
            [escapeshellarg('/var/log/caddy/access.log'), 'else sudo -n "$@"'], [escapeshellarg("{$this->dir}/access.log"), 'else "$@"'], $command));
        $process->mustRun();

        return $process->getOutput();
    }

    private function entry(int $status, string $uri, string $ip, ?string $ref = null, string $ua = 'Mozilla/5.0 Firefox/140.0'): string
    {
        return (string) json_encode(['ts' => time() - 60, 'status' => $status, 'request' => ['client_ip' => $ip, 'host' => 'example.com', 'uri' => $uri,
            'headers' => ($ref ? ['Referer' => [$ref]] : []) + ['User-Agent' => [$ua]]]]);
    }

    public function test_a_scanner_that_loads_the_home_page_first_makes_no_broken_link(): void
    {
        $home = 'https://example.com/';
        $scanner = '203.0.113.66';
        $out = new Output($this->readLog((new Checks\NotFound)->command($this->site()), [
            $this->entry(200, '/', $scanner),
            ...array_map(fn ($uri) => $this->entry(404, $uri, $scanner, $home), ['/phpinfo.php', '/storage/logs/laravel.log', '/telescope/requests', '/config.php.bak', '/api/config']),
            $this->entry(200, '/', '198.51.100.7'),
            $this->entry(404, '/old-post', '198.51.100.7', $home),
        ]));
        $this->assertSame('4', $out->pairs()['attempts'], '/api/config is on no list: a person decides');
        $this->assertSame('1', $out->pairs()['attackers']);

        Http::fake(['https://example.com/' => Http::response('<a href="/old-post">Old</a>'), '*' => Http::response('', 404)]);
        $result = (new Checks\NotFound)->evaluate($this->site(), $out);
        $this->assertSame(Status::Warn, $result->status);
        $this->assertSame('1 broken link on your own pages: /old-post (linked from /, ×1)', $result->message);

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['https://example.com/' => Http::response('<a href="/new-post">New</a>'), '*' => Http::response('', 404)]);
        $result = (new Checks\NotFound)->evaluate($this->site(), $out);
        $this->assertSame(Status::Ok, $result->status, 'no page links there: nothing to fix');
        $this->assertStringContainsString('4 attack attempts from 1 address, refused', $result->message);
        $this->assertStringContainsString("2 missing addresses claim a link on your pages that isn't there (review: composer server probes web)", $result->message);
    }

    public function test_a_page_behind_a_login_is_not_called_a_broken_link(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => '/login'])]);
        $result = (new Checks\NotFound)->evaluate($this->site(), new Output("total=9\nmissing=1\npaths=1\ntop 1 /x\nbroken 1 /x /account"));
        $this->assertSame(Status::Ok, $result->status);
        $this->assertStringContainsString("1 possible broken link couldn't be checked", $result->message);
    }

    public function test_an_attack_address_answered_with_200_fails_while_it_is_served(): void
    {
        $out = new Output($this->readLog((new Checks\NotFound)->command($this->site()), [$this->entry(200, '//%2eenv?x=1', '203.0.113.66'), $this->entry(200, '/.git/logs/HEAD', '203.0.113.66')]));
        $this->assertContains('served 1 /%2eenv', $out->lines(), 'written another way, it is still .env');

        Http::fake(['https://example.com/%2eenv' => Http::response("APP_KEY=base64:abc\n"), 'https://example.com/.git/logs/HEAD' => Http::response('0000 abc'), '*' => Http::response('', 404)]);
        $result = (new Checks\NotFound)->evaluate($this->site(), $out);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('attackers got an answer from', $result->message);
        $this->assertEqualsCanonicalizing(['/%2eenv', '/.git/logs/HEAD'], $result->details);

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response('', 404)]);
        $result = (new Checks\NotFound)->evaluate($this->site(), $out);
        $this->assertSame(Status::Warn, $result->status, 'gone now, but it may have been copied');
        $this->assertStringContainsString('change them', $result->hint);

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response('<html>Page not found</html>')]);
        $this->assertSame(Status::Ok, (new Checks\NotFound)->evaluate($this->site(), $out)->status, 'a site that answers 200 for everything leaked nothing');
    }

    public function test_healths_own_questions_are_not_attacks(): void
    {
        $out = new Output($this->readLog((new Checks\NotFound)->command($this->site()), [$this->entry(404, '/.env', '198.51.100.7', null, Probes::AGENT)]));
        $this->assertSame('0', $out->pairs()['attempts']);

        Http::fake(['*' => Http::response('', 404)]);
        (new Checks\Exposed)->evaluate($this->site(), null);
        Http::assertSent(fn ($r) => $r->header('User-Agent') === [Probes::AGENT]);
    }

    public function test_the_projects_decisions_change_what_exposed_checks(): void
    {
        Http::fake(['https://example.com/api/config' => Http::response('{"db":"secret"}'), 'https://example.com/telescope' => Http::response('<title>Telescope</title>'), '*' => Http::response('', 404)]);
        $this->assertSame('anyone can download /telescope', (new Checks\Exposed)->evaluate($this->site(), null)->message);

        $this->decided(['/api/config' => 'evil', '/telescope' => 'harmless']);
        $this->assertSame('anyone can download /api/config', (new Checks\Exposed)->evaluate($this->site(), null)->message);
    }

    public function test_the_list_covers_what_is_below_an_entry_and_nothing_beside_it(): void
    {
        $list = Probes::STANDARD;
        $this->assertSame('/telescope', Probes::match('/telescope/requests', $list));
        $this->assertSame('/.git/config', Probes::match('/.git/config', $list));
        $this->assertNull(Probes::match('/telescopes', $list));
        $this->assertNull(Probes::match('/', $list));
        foreach (array_keys($list) as $path) {
            $this->assertNull(Probes::problem($path), $path);
        }
        foreach (['/', 'api', '/a b', '/a?b=1', '/a/', '/<b>'] as $bad) {
            $this->assertNotNull(Probes::problem($bad), $bad);
        }
    }

    public function test_a_broken_decisions_file_says_so(): void
    {
        $this->decided(['/api/config' => 'bad']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/api/config must be "evil" or "harmless"');
        Probes::for($this->site());
    }

    public function test_which_links_a_page_has(): void
    {
        $html = '<a href="/a/b">x</a><a href="c">rel</a><a href="https://www.example.com/www">w</a><a href="https://other.test/other">o</a>'
            .'<!-- --><script>fetch("/api/list?x=1"); var j = {"u":"\/api\/json"};</script><img srcset="/pic.png 2x" src="/i.png"><a href="/sp%20ace">s</a>';
        $has = fn (string $path) => PageLinks::has($html, 'https://example.com/a/', $path);
        foreach (['/a/b', '/a/c', '/www', '/api/list', '/api/json', '/pic.png', '/i.png', '/sp%20ace'] as $yes) {
            $this->assertTrue($has($yes), $yes);
        }
        foreach (['/other', '/b', '/list', '/api', '/', '/config.php.bak'] as $no) {
            $this->assertFalse($has($no), $no);
        }
    }

    public function test_the_command_saves_decisions_and_says_when_one_is_served(): void
    {
        Http::fake(['https://example.com/api/config' => Http::response('{}'), '*' => Http::response('', 404)]);
        $this->artisan('server:probes', ['name' => 'web', '--evil' => ['/old.bak'], '--harmless' => ['/apple-touch-icon.png']])
            ->expectsOutputToContain('1 evil, 1 harmless')->assertSuccessful();
        $this->artisan('server:probes', ['name' => 'web', '--evil' => ['/api/config']])
            ->expectsOutputToContain('/api/config is served right now')->assertFailed();
        $this->assertSame(['/api/config' => 'evil', '/apple-touch-icon.png' => 'harmless', '/old.bak' => 'evil'], Probes::decisions($this->site()), 'earlier decisions stay');

        $this->artisan('server:probes', ['name' => 'web', '--harmless' => ['/telescope/requests']])
            ->expectsOutputToContain('through /telescope')->assertFailed();
        $this->artisan('server:probes', ['name' => 'web', '--evil' => ['/']])->assertFailed();
    }

    public function test_the_review_asks_and_saves_the_answers(): void
    {
        $new = fn (string $path, ?string $from = null) => ['path' => $path, 'times' => 2, 'visitors' => 1, 'hostile' => $from !== null, 'from' => $from];
        $log = json_encode(['days' => 14, 'attempts' => 41, 'attackers' => 3, 'known' => [$new('/.env')],
            'new' => [$new('/api/config', '/'), $new('/old-post', '/'), $new('/favicon.png'), $new('/other')]]);
        file_put_contents("{$this->dir}/log.json", $log);
        file_put_contents("{$this->dir}/ssh", "#!/bin/sh\ncat >/dev/null\ncat '{$this->dir}/log.json'\n");   // stands in for ssh
        chmod("{$this->dir}/ssh", 0755);
        $this->app->instance(Ssh::class, new Ssh([], "{$this->dir}/ssh"));
        Http::fake(['https://example.com/' => Http::response('<a href="/old-post">Old</a>'), '*' => Http::response('', 404)]);

        $this->artisan('server:probes', ['name' => 'web'])
            ->expectsOutputToContain('41 attack attempts from 3 addresses in the last 14 days')
            ->expectsOutputToContain('/old-post is a broken link on /')
            ->expectsChoice('Which are attacks? No page of yours should ever answer there.', ['/api/config'], ['/api/config', '/favicon.png', '/other'])
            ->expectsChoice("Which are harmless? They won't be shown again.", ['/favicon.png'], ['/favicon.png', '/other'])
            ->expectsOutputToContain('The site serves it to nobody')
            ->assertSuccessful();

        $this->assertSame(['/api/config' => 'evil', '/favicon.png' => 'harmless'], Probes::decisions($this->site()));
    }

    public function test_the_review_puts_what_attackers_asked_first_and_shows_no_addresses(): void
    {
        $json = $this->readLog(ProbesCommand::script($this->site()), [
            $this->entry(404, '/favicon.png', '198.51.100.7'), $this->entry(404, '/favicon.png', '198.51.100.8'),
            $this->entry(404, '/.env', '203.0.113.66'), $this->entry(403, '/telescope/requests', '203.0.113.66'),
            $this->entry(404, '/api/config', '203.0.113.66', 'https://example.com/'),
            $this->entry(404, "/<fg=red>\e[2J", '203.0.113.67'),
            $this->entry(404, '/.env', '198.51.100.9', null, Probes::AGENT),
        ]);
        $found = json_decode($json, true);
        $this->assertSame([2, 1], [$found['attempts'], $found['attackers']]);
        $this->assertSame(['/.env', '/telescope'], array_column($found['known'], 'path'));
        $this->assertSame(['path' => '/api/config', 'times' => 1, 'visitors' => 1, 'hostile' => true, 'from' => '/'], $found['new'][0]);
        $this->assertSame(['/api/config', '/favicon.png', '/?fg=red??[2J'], array_column($found['new'], 'path'), 'nothing that could change the terminal');
        $this->assertStringNotContainsString('203.0.113', $json);
        $this->assertStringNotContainsString('198.51.100', $json);
    }
}
