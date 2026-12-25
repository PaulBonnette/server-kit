<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** exposed, sitemap and not-found: what the site shows the outside world. */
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

    public function test_a_missing_sitemap_and_a_closed_robots_txt_warn(): void
    {
        Http::fake([
            'example.com/robots.txt' => Http::response("User-agent: *\nDisallow: /\n"),
            'example.com/sitemap.xml' => Http::response('Not found', 404),
        ]);
        $result = (new Checks\Sitemap)->evaluate($this->site(), null);
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('no sitemap: /sitemap.xml answered 404', $result->message);
        $this->assertStringContainsString('shuts every search engine out', $result->message);

        $this->assertFalse(Checks\Sitemap::blocksEveryone("User-agent: BadBot\nDisallow: /\n\nUser-agent: *\nDisallow:\n"));
    }

    public function test_not_found_reports_404s_and_warns_on_broken_links(): void
    {
        $check = new Checks\NotFound;
        $quiet = new Output("total=3011\nmissing=340\npaths=338\ntop 10 /sitemap.xml\ntop 8 /.git/config\ntop 7 /_next/static/x.js");
        $result = $check->evaluate($this->site(), $quiet);
        $this->assertSame(Status::Ok, $result->status);
        $this->assertSame('340 of 3011 requests in 24 h were 404s (338 addresses); most asked: /sitemap.xml ×10, /.git/config ×8, /_next/static/x.js ×7', $result->message);

        Http::fake(['https://example.com/blog' => Http::response('<a href="/blog/old-post">Old</a>')]);
        $broken = new Output("total=50\nmissing=2\npaths=1\ntop 2 /blog/old-post\nbroken 2 /blog/old-post /blog");
        $result = $check->evaluate($this->site(), $broken);
        $this->assertSame(Status::Warn, $result->status);
        $this->assertSame('1 broken link on your own pages: /blog/old-post (linked from /blog, ×2)', $result->message);

        $this->assertSame(Status::Skip, $check->evaluate($this->site(), new Output('log=none'))->status);
    }

    /** The script itself, on a small access log in Caddy's JSON format. */
    public function test_not_found_reads_caddys_log(): void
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

        $command = str_replace(escapeshellarg('/var/log/caddy/access.log'), escapeshellarg($log), (new Checks\NotFound)->command($this->site()));
        $process = Process::fromShellCommandline("asroot() { \"\$@\"; }\n".$command);
        $process->run();
        unlink($log);

        $out = new Output($process->getOutput());
        $this->assertSame(['total' => '9', 'missing' => '7', 'paths' => '5'], array_intersect_key($out->pairs(), array_flip(['total', 'missing', 'paths'])));
        $this->assertContains('top 3 /.git/config', $out->lines());
        $this->assertContains('broken 1 /blog/old /blog', $out->lines());
        $this->assertSame(['broken 1 /blog/old /blog'], array_values(preg_grep('/^broken /', $out->lines())), "a crawler's or a scanner's 404 isn't a broken link");
        // Only Caddy and root can open /var/log/caddy: looking for the log without root says it isn't there.
        $this->assertStringContainsString("asroot test -e '/var/log/caddy/access.log'", (new Checks\NotFound)->command($this->site()));
    }
}
