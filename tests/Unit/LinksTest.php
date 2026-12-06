<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Links\Crawler;
use PaulBonnette\ServerKit\Tests\TestCase;

class LinksTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('server-kit.servers', [
            'web' => ['host' => 'localhost', 'user' => 'deploy', 'url' => 'https://example.com'],
            'pi' => ['host' => 'localhost', 'user' => 'pi', 'type' => 'python-pi'],
        ]);
    }

    /** A small site: the sitemap lists /about; /about links to a page that's gone and a missing picture. */
    private function fakeSite(): void
    {
        $html = fn (string $body) => Http::response("<html><body>{$body}</body></html>", 200, ['Content-Type' => 'text/html; charset=utf-8']);
        Http::fake(function ($request) use ($html) {
            $url = $request->url();

            return match (true) {
                $url === 'https://example.com/robots.txt' => Http::response("User-agent: *\nDisallow:\n\nSitemap: https://example.com/sitemap.xml\n"),
                $url === 'https://example.com/sitemap.xml' => Http::response('<?xml version="1.0"?><urlset><url><loc>https://example.com/</loc></url><url><loc>https://example.com/about</loc></url></urlset>'),
                $url === 'https://example.com/' => $html('<a href="/about">About</a> <a href="blog/">Blog</a> <a href="#top">top</a> <a href="mailto:a@b.c">mail</a> <img src="/logo.png">'),
                $url === 'https://example.com/about' => $html('<a href="/old-post">old</a> <img src="/missing.png"> <a href="https://elsewhere.test/page">elsewhere</a> <a href="https://gone.invalid/">gone</a>'),
                $url === 'https://example.com/blog/' => $html('<a href="../about#team">About us</a>'),
                $url === 'https://example.com/logo.png' => Http::response('png', 200, ['Content-Type' => 'image/png']),
                $url === 'https://elsewhere.test/page' => Http::response('', 403),
                str_starts_with($url, 'https://gone.invalid') => throw new ConnectionException('Could not resolve host: gone.invalid'),
                default => Http::response('Not found', 404, ['Content-Type' => 'text/html']),
            };
        });
    }

    public function test_it_finds_broken_links_and_where_they_are(): void
    {
        $this->fakeSite();
        $report = (new Crawler('https://example.com'))->crawl();

        $this->assertSame(3, $report->pages);
        $this->assertEqualsCanonicalizing(['https://example.com/old-post', 'https://example.com/missing.png'], array_keys($report->broken()));
        $this->assertSame(['/about'], $report->linkedFrom('https://example.com/old-post'));
        $this->assertSame(['/', '/blog/'], $report->linkedFrom('https://example.com/about'));
        $this->assertSame([], $report->doubtful(), 'other sites are only checked with --external');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'elsewhere.test'));
    }

    public function test_external_links_are_checked_once_and_never_crawled(): void
    {
        $this->fakeSite();
        $report = (new Crawler('https://example.com', external: true))->crawl();

        $this->assertArrayHasKey('https://gone.invalid/', $report->broken());
        $this->assertSame(['https://elsewhere.test/page' => 403], $report->doubtful(), 'a 403 may only mean the site refuses robots');
    }

    public function test_max_pages_stops_the_crawl(): void
    {
        $this->fakeSite();
        $report = (new Crawler('https://example.com', maxPages: 1))->crawl();

        $this->assertSame(1, $report->pages);
        $this->assertTrue($report->stoppedEarly);
    }

    public function test_links_in_skips_data_and_quoted_angle_brackets(): void
    {
        $html = '<link rel="icon" href="data:image/svg+xml,<svg xmlns=\'x\'><path/></svg>"><a href=\'/a?b=1&amp;c=2\'>x</a><img src=/pic.png><link rel="preconnect" href="https://fonts.test">';
        $this->assertSame([
            ['https://example.com/a?b=1&c=2', true],
            ['https://example.com/pic.png', false],
        ], Crawler::linksIn($html, 'https://example.com/'));
    }

    public function test_resolve(): void
    {
        $page = 'https://example.com/blog/post?x=1';
        $this->assertSame('https://example.com/blog/other', Crawler::resolve('other', $page));
        $this->assertSame('https://example.com/about', Crawler::resolve('../about', $page));
        $this->assertSame('https://example.com/a/b', Crawler::resolve('/a/./c/../b', $page));
        $this->assertSame('https://cdn.test/x.js', Crawler::resolve('//cdn.test/x.js', $page));
        $this->assertSame('https://example.com/blog/post?page=2', Crawler::resolve('?page=2', $page));
        $this->assertSame('https://example.com/', Crawler::resolve('HTTPS://Example.com', $page));
        $this->assertNull(Crawler::resolve('ftp://example.com/file', $page));
    }

    public function test_command_exits_with_failure_and_lists_the_broken_links(): void
    {
        $this->fakeSite();

        $this->artisan('server:links')
            ->expectsOutputToContain('/old-post  404')
            ->expectsOutputToContain('linked from /about')
            ->assertFailed();

        Artisan::call('server:links', ['--json' => true]);
        $json = json_decode(Artisan::output(), true);
        $this->assertSame(['web'], array_keys($json), 'only servers with a domain');
        $this->assertCount(2, $json['web']['broken']);
    }

    public function test_command_succeeds_when_every_link_works(): void
    {
        Http::fake([
            'https://example.com/robots.txt' => Http::response('', 404),
            'https://example.com/sitemap.xml' => Http::response('', 404),
            'https://example.com/' => Http::response('<a href="/">home</a>', 200, ['Content-Type' => 'text/html']),
        ]);

        $this->artisan('server:links', ['servers' => ['web']])
            ->expectsOutputToContain('every link works')
            ->assertSuccessful();
    }
}
