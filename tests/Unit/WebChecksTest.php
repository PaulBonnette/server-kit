<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** exposed, sitemap and broken-links: what the site shows the outside world. */
class WebChecksTest extends TestCase
{
    private function site()
    {
        return $this->server(['url' => 'https://example.com']);
    }

    public function test_exposed_fails_only_when_the_real_file_comes_back(): void
    {
        // A site that answers 200 with its own "not found" page for everything is fine.
        Http::fake(['*' => Http::response('<html>Page not found</html>', 200)]);
        $this->assertSame(Status::Ok, (new Checks\Exposed)->evaluate($this->site(), null)->status);
    }

    public function test_exposed_fails_when_env_or_git_is_served(): void
    {
        Http::fake(fn ($request) => match (parse_url($request->url(), PHP_URL_PATH)) {
            '/.env' => Http::response("APP_NAME=Shop\nAPP_KEY=base64:abc\n"),
            '/.git/config' => Http::response("[core]\n\trepositoryformatversion = 0\n"),
            default => Http::response('', 404),
        });
        $result = (new Checks\Exposed)->evaluate($this->site(), null);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertSame('anyone can download /.env, /.git/config', $result->message);
    }

    public function test_exposed_finds_the_database_backups_tokens_and_laravels_tools(): void
    {
        Http::fake(fn ($request) => match (parse_url($request->url(), PHP_URL_PATH)) {
            '/database/database.sqlite' => Http::response("SQLite format 3\x00\x10\x00", 206),   // just the start: Range
            '/site.zip' => Http::response("PK\x03\x04\x14\x00", 206),
            '/dump.sql' => Http::response("-- MySQL dump 10.13\nCREATE TABLE `users` (\n"),
            '/auth.json' => Http::response('{"github-oauth": {"github.com": "ghp_x"}}'),
            '/_ignition/health-check' => Http::response('{"can_execute_commands":true}'),
            '/.env~' => Http::response("APP_KEY=base64:abc\n"),
            default => Http::response('', 404),
        });

        $result = (new Checks\Exposed)->evaluate($this->site(), null);

        $this->assertSame(Status::Fail, $result->status);
        $this->assertEqualsCanonicalizing(['/database/database.sqlite', '/site.zip', '/dump.sql', '/auth.json', '/_ignition/health-check', '/.env~'], $result->details);
        Http::assertSent(fn ($request) => $request->header('Range') === ['bytes=0-65535']);
    }

    public function test_exposed_warns_when_the_site_does_not_answer(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect'));

        $result = (new Checks\Exposed)->evaluate($this->site(), null);

        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('did not answer: cURL error 7', $result->message);
    }

    public function test_sitemap(): void
    {
        Http::fake([
            'example.com/robots.txt' => Http::response("User-agent: *\nDisallow:\nSitemap: https://example.com/sitemap.xml\n"),
            'example.com/sitemap.xml' => Http::response('<?xml version="1.0"?><urlset><url><loc>https://example.com/</loc></url><url><loc>https://example.com/blog</loc></url></urlset>'),
        ]);
        $result = (new Checks\Sitemap)->evaluate($this->site(), null);
        $this->assertSame(Status::Ok, $result->status);
        $this->assertSame('sitemap lists 2 pages, robots.txt points to it', $result->message);
    }

    public function test_the_health_page_does_not_belong_in_the_sitemap(): void
    {
        $sitemap = '';
        Http::fake([
            'example.com/robots.txt' => Http::response("User-agent: *\nDisallow:\nSitemap: https://example.com/sitemap.xml\n"),
            'example.com/sitemap.xml' => function () use (&$sitemap) {
                return Http::response("<urlset><url><loc>https://example.com/</loc></url>{$sitemap}</urlset>");
            },
        ]);
        foreach (['https://example.com/up', 'https://example.com/up/', '<![CDATA[https://example.com/up]]>'] as $url) {
            $sitemap = "<url><loc>{$url}</loc></url>";
            $result = (new Checks\Sitemap)->evaluate($this->site(), null);
            $this->assertSame(Status::Fail, $result->status, $url);
            $this->assertStringContainsString('the sitemap lists /up', $result->message);
            $this->assertStringContainsString('generated::', (string) $result->hint);
        }
        foreach (['https://example.com/upgrade', 'https://example.com/blog/up'] as $url) {
            $sitemap = "<url><loc>{$url}</loc></url>";
            $this->assertSame(Status::Ok, (new Checks\Sitemap)->evaluate($this->site(), null)->status, $url);
        }
    }

    public function test_the_sitemap_is_made_by_the_package_and_is_under_a_week_old(): void
    {
        Http::fake([
            'example.com/robots.txt' => Http::response("User-agent: *\nDisallow:\nSitemap: https://example.com/sitemap.xml\n"),
            'example.com/sitemap.xml' => Http::response('<urlset><url><loc>https://example.com/</loc></url></urlset>'),
        ]);
        $now = 1_800_000_000;
        $says = function (string $package, ?int $age, array $config = []) use ($now): array {
            $server = $this->server(['url' => 'https://example.com', 'source' => 'git@github.com:you/shop.git'], $config);
            $result = (new Checks\Sitemap)->evaluate($server, new Output("sitemap_package={$package}\nsitemap_made=".($age === null ? '' : $now - $age)."\nsitemap_now={$now}"));

            return [$result->status, $result->message, (string) $result->hint];
        };
        $day = 86400;
        $this->assertSame([Status::Ok, 'sitemap lists 1 page, made 5h ago, robots.txt points to it'], array_slice($says('yes', 5 * 3600), 0, 2));
        $this->assertSame([Status::Ok, 'sitemap lists 1 page, made 6 days ago, robots.txt points to it'], array_slice($says('yes', 7 * $day - 1), 0, 2));

        [$status, $message, $hint] = $says('yes', 9 * $day);
        $this->assertSame([Status::Fail, "the sitemap is 9 days old: its nightly job doesn't run, or fails"], [$status, $message]);
        $this->assertStringContainsString('composer server sitemap web', $hint);
        $this->assertStringContainsString('schedule:list', $hint);
        $this->assertSame(Status::Ok, $says('yes', 9 * $day, ['app.sitemap_days' => 30])[0]);

        $this->assertStringContainsString('no sitemap made yet', $says('yes', null)[1]);
        [$status, $message, $hint] = $says('no', null);
        $this->assertSame([Status::Warn, "spatie/laravel-sitemap isn't installed, so nothing keeps the sitemap up to date"], [$status, $message]);
        $this->assertStringContainsString("'sitemap_package' => false", $hint, 'the way out');

        // A site that makes its own, or that nobody can see without a password: not asked for.
        $this->assertSame(Status::Ok, $says('no', null, ['app.sitemap_package' => false])[0]);
        $own = $this->server(['url' => 'https://example.com'], ['app.sitemap_package' => false]);
        $this->assertNull((new Checks\Sitemap)->command($own));
        $this->assertNull((new Checks\Sitemap)->command($this->server(['url' => 'https://example.com', 'basic_auth' => 'me:long-password'])));
    }

    /** What it asks the server, run for real against a pretend app. */
    public function test_the_sitemap_check_reads_the_package_and_the_age_on_the_server(): void
    {
        Http::fake(['*' => Http::response('<urlset><url><loc>https://example.com/</loc></url></urlset>')]);
        $server = $this->server(['url' => 'https://example.com', 'source' => 'git@github.com:you/shop.git']);
        $dir = sys_get_temp_dir().'/sk-sitemap-'.bin2hex(random_bytes(4));
        $ask = function () use ($server, $dir): array {
            $p = new Process(['bash', '-c', 'asroot() { "$@"; }; sudo() { shift 3; "$@"; }; '.str_replace((string) $server->path, $dir, (string) (new Checks\Sitemap)->command($server))]);
            $p->run();

            return (new Output($p->getOutput()))->pairs();
        };
        try {
            $this->assertSame([], $ask(), 'nothing deployed');
            mkdir("{$dir}/current/public", 0755, true);
            touch("{$dir}/current/artisan");
            $this->assertSame(['no', ''], [$ask()['sitemap_package'], $ask()['sitemap_made']]);
            mkdir("{$dir}/current/vendor/spatie/laravel-sitemap", 0755, true);
            touch("{$dir}/current/public/sitemap.xml", 1_700_000_000);
            $this->assertSame(['yes', '1700000000'], [$ask()['sitemap_package'], $ask()['sitemap_made']]);
            $this->assertArrayNotHasKey('sitemap_job', $ask(), 'Laravel said nothing: not known');
            file_put_contents("{$dir}/current/artisan", '<?php echo "0 3 * * *  php artisan sitemap:generate\n";');
            $this->assertSame('yes', $ask()['sitemap_job']);
            file_put_contents("{$dir}/current/artisan", '<?php echo "INFO  No scheduled tasks have been defined.\n";');
            $this->assertSame('no', $ask()['sitemap_job']);
            $answer = (new Checks\Sitemap)->evaluate($server, new Output("sitemap_package=yes\nsitemap_made=1\nsitemap_now=2\nsitemap_job=no"));
            $this->assertSame(Status::Fail, $answer->status);
            $this->assertStringContainsString('no job makes the sitemap', $answer->message);
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    public function test_a_missing_sitemap_and_a_closed_robots_txt_warn(): void
    {
        Http::fake([
            'example.com/robots.txt' => Http::response("User-agent: *\nDisallow: /\n"),
            'example.com/sitemap.xml' => Http::response('Not found', 404),
        ]);
        $result = (new Checks\Sitemap)->evaluate($this->site(), null);
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('no sitemap: /sitemap.xml answered 404', $result->message);
        $this->assertStringContainsString('shuts every search engine out', $result->message);
        $this->assertStringContainsString('Run: composer server sitemap web  (adds spatie/laravel-sitemap', (string) $result->hint);

        // One that breaks isn't missing: no package needed.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['example.com/robots.txt' => Http::response("User-agent: *\nDisallow:\n"), 'example.com/sitemap.xml' => Http::response('', 500)]);
        $broken = (new Checks\Sitemap)->evaluate($this->site(), null);
        $this->assertStringContainsString('answered 500', $broken->message);
        $this->assertStringNotContainsString('composer server sitemap', (string) $broken->hint);

        $this->assertFalse(Checks\Sitemap::blocksEveryone("User-agent: BadBot\nDisallow: /\n\nUser-agent: *\nDisallow:\n"));
    }

    public function test_broken_links_says_none_or_lists_them_and_nothing_else(): void
    {
        $dir = sys_get_temp_dir().'/sk-links-'.bin2hex(random_bytes(4));
        mkdir("{$dir}/config", 0777, true);
        config(['server-kit.project' => $dir, 'server-kit.servers' => ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'url' => 'https://example.com']]]);
        $check = new Checks\BrokenLinks;
        $this->assertSame('broken-links', $check->name());
        $result = $check->evaluate($this->site(), new Output('total=3011'));
        $this->assertSame([Status::Ok, 'none'], [$result->status, $result->message]);

        Http::fake(['https://example.com/blog' => Http::response('<a href="/blog/old-post">Old</a>'), '*' => Http::response('', 404)]);
        $broken = new Output("total=50\nbroken 2 /blog/old-post /blog\nbroken 1 /made-up /blog");
        $result = $check->evaluate($this->site(), $broken);
        $this->assertSame([Status::Fail, '/blog/old-post (on /blog)'], [$result->status, $result->message]);
        $this->assertStringContainsString('composer server links web --allow=/blog/old-post', (string) $result->hint);

        // Allowed: kept in the project, and quiet from then on, until taken back.
        $this->artisan('server:links', ['servers' => ['web'], '--allow' => ['https://example.com/blog/old-post?x=1']])->assertSuccessful();
        $this->assertSame(['allowed' => ['/blog/old-post']], json_decode((string) file_get_contents("{$dir}/config/server-kit-links.json"), true));
        $this->assertSame('none', $check->evaluate($this->site(), $broken)->message);
        $this->artisan('server:links', ['servers' => ['web'], '--disallow' => ['/blog/old-post']])->assertSuccessful();
        $this->assertSame(Status::Fail, $check->evaluate($this->site(), $broken)->status);

        $this->assertSame(Status::Skip, $check->evaluate($this->site(), new Output('log=none'))->status);
        exec('rm -rf '.escapeshellarg($dir));
    }

    public function test_leaks_says_none_with_the_number_of_checks_or_lists_the_files(): void
    {
        $dir = sys_get_temp_dir().'/sk-leaks-'.bin2hex(random_bytes(4));
        mkdir("{$dir}/public", 0777, true);
        $server = $this->server(['url' => 'https://example.com', 'path' => $dir]);
        $check = new Checks\Leaks;
        $run = function () use ($check, $server) {
            $script = new Process(['bash', '-c', "asroot() { \"\$@\"; }\n".$check->command($server)]);
            $script->run();

            return $check->evaluate($server, new Output($script->getOutput()));
        };
        Http::fake(['*' => Http::response('', 404)]);

        // The addresses, public/, the app's folder; there is no access log here (a part that stops early stops only itself).
        $result = $run();
        $this->assertSame(Status::Ok, $result->status, $result->message);
        $this->assertSame('none ('.(count(\PaulBonnette\ServerKit\Health\Probes::STANDARD) + 2).' checks)', $result->message);

        touch("{$dir}/.env.swp");
        touch("{$dir}/public/dump.sql");
        $result = $run();
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('dump.sql', $result->message);
        $this->assertStringContainsString('on the server: .env.swp, left by an editor', $result->message);
        $this->assertStringContainsString("-- sudo rm -f {$dir}/.env.swp  (", (string) $result->hint);
        exec('rm -rf '.escapeshellarg($dir));
    }

    /** The script itself, on a small access log in Caddy's JSON format. */
    /** The list sitemap:generate leaves, read on the server and checked again before anything is reported. */
    public function test_broken_links_reports_what_the_nightly_job_found_until_it_is_repaired(): void
    {
        $dir = sys_get_temp_dir().'/sk-nightly-'.bin2hex(random_bytes(4));
        mkdir("{$dir}/storage/app", 0755, true);
        $list = fn (int $age) => file_put_contents("{$dir}/storage/app/broken-links.json", json_encode(['checked' => time() - $age, 'pages' => 103, 'broken' => [
            ['url' => 'https://example.com/gone?x=1', 'status' => 404, 'page' => 'https://example.com/blog'],
            ['url' => 'https://example.com/repaired', 'status' => 404, 'page' => 'https://example.com/blog'],
            ['url' => 'https://example.com/unlinked', 'status' => 500, 'page' => 'https://example.com/blog'],
            ['url' => "https://example.com/a;b\e[31m<fg=red>", 'status' => 0, 'page' => 'https://example.com/members'],
        ]]));
        $server = $this->server(['url' => 'https://example.com', 'path' => $dir], ['app.web_server' => 'nginx']);
        $check = new Checks\BrokenLinks;
        $run = function () use ($check, $server): \PaulBonnette\ServerKit\Health\Result {
            $script = new Process(['bash', '-c', "asroot() { \"\$@\"; }\n".str_replace(escapeshellarg('/var/log/caddy/access.log'), '/nowhere', (string) $check->command($server))]);
            $script->run();

            return $check->evaluate($server, new Output($script->getOutput()));
        };
        $this->assertSame(Status::Skip, $run()->status, 'no list and no log');

        Http::fake([
            'example.com/blog' => Http::response('<a href="/gone?x=1">a</a><a href="/repaired">b</a>'),
            'example.com/repaired' => Http::response('', 301, ['Location' => '/blog']),
            'example.com/members' => Http::response('', 302, ['Location' => '/login']),
            '*' => Http::response('', 404),
        ]);
        $list(5 * 3600);
        $result = $run();
        $this->assertSame(Status::Fail, $result->status);
        $this->assertSame(['/gone?x=1 (on /blog)', '/a;b_[31m%3Cfg=red%3E (on /members)'], $result->details);
        $this->assertStringEndsWith('--allow=/gone', (string) $result->hint);
        $this->assertSame($result->message, $run()->message, 'the same answer every time');

        // Repaired: it shows at once, without waiting for the next night.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response('', 200)]);
        $result = $run();
        $this->assertSame([Status::Ok, 'none (103 pages visited 5h ago)'], [$result->status, $result->message]);

        $list(8 * 86400);
        $this->assertSame(Status::Skip, $run()->status, 'too old to go by');
        exec('rm -rf '.escapeshellarg($dir));
    }

    public function test_the_addresses_in_the_sitemap_are_checked_without_opening_them(): void
    {
        $says = function (array $urls, string $robots = "User-agent: *\nDisallow:\n"): \PaulBonnette\ServerKit\Health\Result {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake([
                'example.com/robots.txt' => Http::response($robots."Sitemap: https://example.com/sitemap.xml\n"),
                'example.com/sitemap.xml' => Http::response('<urlset>'.implode('', array_map(fn ($u) => "<url><loc>{$u}</loc></url>", $urls)).'</urlset>'),
            ]);
            $result = (new Checks\Sitemap)->evaluate($this->site(), null);
            Http::assertSentCount(2);

            return $result;
        };
        $home = 'https://example.com/';
        $this->assertSame(Status::Ok, $says([$home, 'https://example.com', 'https://EXAMPLE.com/uploads', 'https://example.com/administration'])->status);
        foreach ([
            'not on https://example.com: http://example.com/a, https://example.com.evil.test/' => [[$home, 'http://example.com/a', 'https://example.com.evil.test/']],
            'the same address twice: /a' => [[$home, 'https://example.com/a', 'https://example.com/a']],
            'private pages: /login, /admin/users' => [[$home, 'https://example.com/login', 'https://example.com/admin/users']],
            'tells search engines to skip: /drafts/x, /a.pdf' => [[$home, 'https://example.com/drafts/x', 'https://example.com/drafts/open', 'https://example.com/a.pdf'],
                "User-agent: Other\nDisallow: /\n\nUser-agent: *\nDisallow: /drafts/\nAllow: /drafts/open\nDisallow: /*.pdf$\n"],
        ] as $message => $given) {
            $result = $says(...$given);
            $this->assertSame(Status::Fail, $result->status, $message);
            $this->assertStringEndsWith($message, $result->message);
            $this->assertNotNull($result->hint);
        }
    }

    public function test_broken_links_reads_caddys_log(): void
    {
        if ((new Process(['python3', '--version']))->run() !== 0) {
            $this->markTestSkipped('no python3');
        }
        $now = time();
        $browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Firefox/140.0';
        $entry = fn (int $status, string $uri, ?string $ref = null, int $age = 60, string $ua = '', string $ip = '198.51.100.7') => json_encode([
            'ts' => $now - $age, 'status' => $status,
            'request' => ['client_ip' => $ip, 'host' => 'example.com', 'user' => 'deploy', 'uri' => $uri, 'headers' => ($ref ? ['Referer' => [$ref]] : []) + ['User-Agent' => [$ua ?: $browser]]],
        ]);
        $log = tempnam(sys_get_temp_dir(), 'caddy');
        file_put_contents($log, implode("\n", [
            $entry(200, '/'),
            $entry(200, '/blog', null, 61),   // the visitor loads /blog, then clicks its broken link
            $entry(404, '/.git/config'),
            $entry(404, '/.git/config?x=1'),
            $entry(404, '/blog/old', 'https://example.com/blog'),
            $entry(404, '/elsewhere', 'https://other.site/page'),
            $entry(404, '/yesterday', null, 90000),
            // a scanner: says it came from /blog, but never loaded it
            $entry(404, '/xmlrpc.php', 'https://example.com/blog', 60, '', '203.0.113.66'),
            $entry(404, '/.git/config', 'https://example.com/.git/config', 60, '', '203.0.113.66'),
            // Google re-reading an old copy of a page: not a broken link
            $entry(404, '/_next/static/old.js', 'https://example.com/blog', 60, 'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) Chrome/141 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'),
            'not json',
        ])."\n");

        $command = str_replace(escapeshellarg('/var/log/caddy/access.log'), escapeshellarg($log), (new Checks\BrokenLinks)->command($this->site()));
        $process = Process::fromShellCommandline("asroot() { \"\$@\"; }\n".$command);
        $process->run();
        unlink($log);

        $out = new Output($process->getOutput());
        $this->assertSame('9', $out->pairs()['total']);
        $this->assertContains('broken 1 /blog/old /blog', $out->lines());
        $this->assertSame(['broken 1 /blog/old /blog'], array_values(preg_grep('/^broken /', $out->lines())), "a crawler's or a scanner's 404 isn't a broken link");
        // Only Caddy and root can open /var/log/caddy: looking for the log without root says it isn't there.
        $this->assertStringContainsString("asroot test -e '/var/log/caddy/access.log'", (new Checks\BrokenLinks)->command($this->site()));
    }
}
