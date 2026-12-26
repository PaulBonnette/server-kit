<?php

namespace PaulBonnette\ServerKit\Links;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\BasicAuth;

/**
 * Does a page of the site really link to an address? A 404 in the log names the page it
 * says it came from (its referrer), but a scanner can write anything there. So the page
 * itself is read, the way a visitor gets it, and the address looked for in it.
 */
final class PageLinks
{
    /** Pages read at most: a log can name many. */
    private const MAX_PAGES = 20;

    /**
     * @param  list<array{0: string, 1: string}>  $pairs  [address, page it is said to be linked from], both as paths
     * @return list<?bool> for each: true = the page links to it, false = it doesn't, null = the page couldn't be read
     */
    public static function check(Server $server, array $pairs): array
    {
        if ($server->url === null || $pairs === []) {
            return array_fill(0, count($pairs), null);
        }
        $site = rtrim($server->url, '/');
        $pages = array_slice(array_values(array_unique(array_filter(array_column($pairs, 1), fn ($p) => str_starts_with($p, '/')))), 0, self::MAX_PAGES);

        $bodies = [];
        foreach (array_chunk($pages, 5) as $batch) {
            $answers = Http::pool(fn (Pool $pool) => array_map(
                fn (string $page) => BasicAuth::apply($pool->as($page), $server)->withUserAgent(Crawler::AGENT)->timeout(10)->withoutRedirecting()->get($site.$page),
                $batch,
            ));
            foreach ($batch as $page) {
                $answer = $answers[$page] ?? null;
                // A redirect (to a login) or an error isn't the page the visitor saw.
                $bodies[$page] = $answer instanceof Response && $answer->successful() ? $answer->body() : null;
            }
        }

        return array_map(fn (array $pair) => isset($bodies[$pair[1]]) ? self::has($bodies[$pair[1]], $site.$pair[1], $pair[0]) : null, $pairs);
    }

    /**
     * Which of these addresses on the site answer now: repaired, or redirected. A page that only needs a login (401, 403)
     * or asks to slow down (429) isn't broken either. Those past the first 50 aren't asked for.
     *
     * @param  list<string>  $addresses  as paths
     * @return list<string>
     */
    public static function working(Server $server, array $addresses): array
    {
        $site = rtrim((string) $server->url, '/');
        $works = [];
        foreach (array_chunk(array_slice($addresses, 0, 50), 5) as $batch) {
            $answers = Http::pool(fn (Pool $pool) => array_map(
                fn (string $address) => BasicAuth::apply($pool->as($address), $server)->withUserAgent(Crawler::AGENT)->timeout(10)->withoutRedirecting()->get($site.$address),
                $batch,
            ));
            foreach ($batch as $address) {
                $answer = $answers[$address] ?? null;
                if ($answer instanceof Response && ($answer->status() < 400 || in_array($answer->status(), [401, 403, 429], true))) {
                    $works[] = $address;
                }
            }
        }

        return $works;
    }

    /** Is $path linked in this page: a link, picture or script, or its address written in the page's own JavaScript? */
    public static function has(string $html, string $pageUrl, string $path): bool
    {
        $host = fn (string $url) => preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        foreach (Crawler::linksIn($html, $pageUrl) as [$link]) {
            if ($host($link) === $host($pageUrl) && rawurldecode((string) (parse_url($link, PHP_URL_PATH) ?: '/')) === rawurldecode($path)) {
                return true;
            }
        }
        if ($path === '/') {
            return false;
        }
        // "/api/x" in a script, srcset="/a.png 2x", url(/b.png), or JSON's "\/api\/x"; not the end of a longer address.
        $text = str_replace('\/', '/', html_entity_decode($html, ENT_QUOTES | ENT_HTML5));

        return preg_match('~(?:["\'`(\s,=]|//'.preg_quote((string) parse_url($pageUrl, PHP_URL_HOST), '~').')'.preg_quote($path, '~').'(?=["\'`)\s,?#<])~', $text) === 1;
    }
}
