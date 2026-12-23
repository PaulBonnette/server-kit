<?php

namespace PaulBonnette\ServerKit\Links;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Every link on a site, checked from the outside, the way a visitor follows it.
 *
 * Starts from the sitemap (the one robots.txt names, or /sitemap.xml) and the
 * home page, reads each page of the site, and follows the links it finds to
 * the site's own pages, pictures, scripts and stylesheets. With $external,
 * links to other sites are checked too (one request each, never crawled).
 * A few requests at a time, so it never looks like an attack on the site.
 */
final class Crawler
{
    public const AGENT = 'server-kit links (+https://github.com/PaulBonnette/server-kit)';

    /** url => status (0 = no answer) */
    private array $status = [];

    /** url => why it had no answer */
    private array $errors = [];

    /** url => [page that links to it => true] */
    private array $from = [];

    private int $pages = 0;

    private int $links = 0;

    private string $host;

    public function __construct(
        private readonly string $site,
        private readonly bool $external = false,
        private readonly int $maxPages = 500,
        private readonly int $concurrency = 6,
        /** [user, password] for this site only: never sent to another host. */
        private readonly ?array $auth = null,
    ) {
        $this->host = strtolower((string) parse_url($site, PHP_URL_HOST));
    }

    /** The password goes only to the site's own host. */
    private function signed(\Illuminate\Http\Client\PendingRequest $request, string $url): \Illuminate\Http\Client\PendingRequest
    {
        if ($this->auth === null || strtolower((string) parse_url($url, PHP_URL_HOST)) !== $this->host) {
            return $request;
        }

        return $request->withBasicAuth($this->auth[0], $this->auth[1]);
    }

    public function crawl(): Report
    {
        $queue = array_merge([$this->site.'/'], $this->sitemap());
        $queue = array_values(array_unique(array_map(fn ($u) => self::clean($u), $queue)));
        foreach ($queue as $url) {
            $this->from[$url] ??= [];
        }

        // Pages of the site: read them, and queue every page they link to.
        while ($queue !== [] && $this->pages < $this->maxPages) {
            $batch = array_splice($queue, 0, $this->concurrency);
            foreach ($this->fetch($batch, 'GET') as $url => $response) {
                if ($response === null || ! $response->successful()) {
                    continue;
                }
                if (! str_contains(strtolower($response->header('Content-Type')), 'html') || $this->pages >= $this->maxPages) {
                    continue;
                }
                $this->pages++;
                foreach (self::linksIn($response->body(), $url) as [$link, $isPage]) {
                    $this->links++;
                    $this->from[$link][$url] = true;
                    if (isset($this->status[$link]) || in_array($link, $queue, true)) {
                        continue;
                    }
                    if ($this->isInternal($link) && $isPage) {
                        $queue[] = $link;
                    } elseif ($this->isInternal($link) || $this->external) {
                        $this->status[$link] = -1;
                    }
                }
            }
        }

        // Pictures, scripts and other sites: one request each, not read.
        $stoppedEarly = $queue !== [];
        $waiting = array_keys(array_filter($this->status, fn ($s) => $s === -1));
        foreach (array_chunk($waiting, $this->concurrency) as $batch) {
            $this->fetch($batch, 'HEAD');
        }

        return new Report($this->site, $this->pages, $this->links, $this->status, $this->errors, $this->from, $stoppedEarly);
    }

    /**
     * @param  list<string>  $urls
     * @return array<string, ?Response>
     */
    private function fetch(array $urls, string $method): array
    {
        $answers = Http::pool(fn (Pool $pool) => array_map(
            fn ($url) => $this->signed($pool->as($url)->withUserAgent(self::AGENT)->timeout(15), $url)->send($method, $url),
            $urls,
        ));

        $out = [];
        foreach ($urls as $url) {
            $answer = $answers[$url] ?? null;
            // Some servers refuse HEAD: ask again with GET.
            if ($method === 'HEAD' && $answer instanceof Response && in_array($answer->status(), [403, 405, 501], true)) {
                try {
                    $answer = $this->signed(Http::withUserAgent(self::AGENT)->timeout(15), $url)->get($url);
                } catch (Throwable $e) {
                    $answer = $e;
                }
            }
            if ($answer instanceof Response) {
                $this->status[$url] = $answer->status();
                $out[$url] = $answer;
            } else {
                $this->status[$url] = 0;
                $this->errors[$url] = $answer instanceof Throwable ? strtok($answer->getMessage(), "\n") : 'no answer';
                $out[$url] = null;
            }
        }

        return $out;
    }

    /** @return list<string> the site's pages the sitemap lists (a sitemap index is followed one level). */
    private function sitemap(): array
    {
        try {
            $robots = $this->signed(Http::withUserAgent(self::AGENT)->timeout(10), $this->site)->get($this->site.'/robots.txt');
            $named = $robots->successful() && preg_match('/^\s*Sitemap:\s*(\S+)/mi', $robots->body(), $m) ? $m[1] : null;
            $body = $this->signed(Http::withUserAgent(self::AGENT)->timeout(20), $this->site)->get($named ?? $this->site.'/sitemap.xml');
            if (! $body->successful()) {
                return [];
            }
            $locs = self::locs($body->body());
            if (str_contains($body->body(), '<sitemapindex')) {
                $pages = [];
                foreach (array_slice($locs, 0, 50) as $child) {
                    $answer = $this->signed(Http::withUserAgent(self::AGENT)->timeout(20), $child)->get($child);
                    $pages = array_merge($pages, $answer->successful() ? self::locs($answer->body()) : []);
                }
                $locs = $pages;
            }
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter($locs, fn ($u) => $this->isInternal($u)));
    }

    /** @return list<string> */
    private static function locs(string $xml): array
    {
        preg_match_all('~<loc>\s*([^<]+?)\s*</loc>~', $xml, $m);

        return array_map(fn ($u) => html_entity_decode($u, ENT_QUOTES | ENT_XML1), $m[1]);
    }

    private function isInternal(string $url): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST)) === $this->host;
    }

    /**
     * The links in a page, as absolute addresses without #fragment, and whether each
     * is a page to read (a link) or a file the page loads (picture, script, stylesheet).
     *
     * @return list<array{0: string, 1: bool}>
     */
    public static function linksIn(string $html, string $pageUrl): array
    {
        $html = preg_replace('~<!--.*?-->~s', '', $html);
        $base = preg_match('~<base\s[^>]*href\s*=\s*["\']([^"\']+)~i', $html, $b) ? self::resolve(html_entity_decode($b[1]), $pageUrl) : $pageUrl;

        $found = [];
        preg_match_all('~<(a|link|img|script|source|iframe|video|audio)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>~i', $html, $tags, PREG_SET_ORDER);
        foreach ($tags as [, $tag, $attrs]) {
            $tag = strtolower($tag);
            if ($tag === 'link' && preg_match('~\brel\s*=\s*["\']?[^"\'>]*\b(preconnect|dns-prefetch|alternate)\b~i', $attrs)) {
                continue;
            }
            foreach (['href', 'src'] as $attr) {
                if (! preg_match('~\b'.$attr.'\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))~i', $attrs, $v)) {
                    continue;
                }
                $value = trim(html_entity_decode($v[1] ?: ($v[2] ?? '') ?: ($v[3] ?? ''), ENT_QUOTES | ENT_HTML5));
                if ($value === '' || $value[0] === '#' || preg_match('~^(mailto|tel|javascript|data|sms|blob):~i', $value)) {
                    continue;
                }
                $url = self::resolve($value, $base);
                if ($url !== null) {
                    $found[$url] = $tag === 'a' || $tag === 'iframe';
                }
            }
        }

        return array_map(fn ($url, $page) => [$url, $page], array_keys($found), array_values($found));
    }

    /** A link as an absolute http(s) address, or null when it isn't one. */
    public static function resolve(string $link, string $base): ?string
    {
        $link = preg_replace('/#.*$/', '', $link);
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $link)) {
            return preg_match('~^https?://~i', $link) ? self::clean($link) : null;
        }
        $b = parse_url($base);
        $origin = ($b['scheme'] ?? 'https').'://'.$b['host'].(isset($b['port']) ? ':'.$b['port'] : '');
        if (str_starts_with($link, '//')) {
            return self::clean(($b['scheme'] ?? 'https').':'.$link);
        }
        if ($link === '') {
            return self::clean($base);
        }
        if (str_starts_with($link, '?')) {
            return self::clean($origin.($b['path'] ?? '/').$link);
        }
        $path = str_starts_with($link, '/') ? $link : preg_replace('~[^/]*$~', '', $b['path'] ?? '/').$link;
        [$path, $query] = array_pad(explode('?', $path, 2), 2, null);

        $parts = [];
        foreach (explode('/', $path) as $i => $part) {
            if ($part === '..') {
                count($parts) > 1 && array_pop($parts);
            } elseif ($part !== '.' && ($part !== '' || $i === 0)) {
                $parts[] = $part;
            }
        }
        $clean = implode('/', $parts);
        if (str_ends_with($path, '/') || str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
            $clean .= '/';
        }

        return self::clean($origin.'/'.ltrim($clean, '/').($query !== null ? '?'.$query : ''));
    }

    /** Lowercase scheme and host, no #fragment, and "/" for an empty path. */
    private static function clean(string $url): string
    {
        $url = preg_replace('/#.*$/', '', $url);
        if (preg_match('~^(https?)://([^/?]+)(.*)$~i', $url, $m)) {
            return strtolower($m[1]).'://'.strtolower($m[2]).($m[3] === '' ? '/' : $m[3]);
        }

        return $url;
    }
}
