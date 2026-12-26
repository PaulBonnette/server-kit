<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use Throwable;

/**
 * Local check: search engines can find the site's pages. robots.txt is there,
 * doesn't shut every search engine out, and names a sitemap; the sitemap
 * answers with a list of pages. Search engines ask for /sitemap.xml whether or
 * not there is one, so a missing one shows up as 404s in the access log.
 * Laravel's health page (/up) is not for visitors, so it doesn't belong in the sitemap.
 */
class Sitemap extends Check
{
    public function name(): string { return 'sitemap'; }

    public function category(): string { return 'web'; }

    public function applies(Server $server): bool
    {
        return $server->app === 'laravel';
    }

    public function advice(Server $server): ?string
    {
        return "Check that the site answers, and that public/ has a sitemap.xml and a robots.txt that names it";
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($server->url === null) {
            return Result::skip('no domain set');
        }
        try {
            $robots = \PaulBonnette\ServerKit\Setup\BasicAuth::apply(Http::timeout(8), $server)->get($server->url.'/robots.txt');
            $text = $robots->successful() ? $robots->body() : null;
            $named = $text !== null && preg_match('/^\s*Sitemap:\s*(\S+)/mi', $text, $m) ? $m[1] : null;
            $sitemap = \PaulBonnette\ServerKit\Setup\BasicAuth::apply(Http::timeout(15), $server)->get($named ?? $server->url.'/sitemap.xml');
        } catch (Throwable $e) {
            return Result::warn("{$server->url} did not answer: ".strtok($e->getMessage(), "\n"));
        }

        $results = [];
        $body = $sitemap->successful() ? $sitemap->body() : '';
        $pages = preg_match('/<(urlset|sitemapindex)\b/', $body) ? preg_match_all('/<loc>/', $body) : null;
        if ($pages === null) {
            $results[] = Result::warn('no sitemap: '.($named ?? '/sitemap.xml').' answered '.$sitemap->status())
                ->withHint($sitemap->status() === 404
                    // Advice only: the package has no command that makes one, and the schedule is the app's own code.
                    ? "Run: composer require spatie/laravel-sitemap  (in the project: the package makes a sitemap by visiting your pages)\n"
                        ."Then schedule it to run every night (https://github.com/spatie/laravel-sitemap), or make /sitemap.xml yourself, and name it in robots.txt: Sitemap: {$server->url}/sitemap.xml"
                    : 'See why '.($named ?? '/sitemap.xml').' answers '.$sitemap->status().': it must be a list of the site\'s pages.');
        } elseif ($named === null && $text !== null) {
            $results[] = Result::warn("robots.txt doesn't name the sitemap")
                ->withHint("Add this line to public/robots.txt: Sitemap: {$server->url}/sitemap.xml");
        }
        if (self::listsHealthPage($body)) {
            $results[] = Result::warn("the sitemap lists /up, Laravel's health page: it is not for visitors or search engines")
                ->withHint("Leave /up out where the sitemap is made. Made from the app's routes? With the routes cached, as on the server, a route without a name gets one that starts with generated:: so leave those out.");
        }
        if ($text === null) {
            $results[] = Result::warn('no robots.txt: /robots.txt answered '.$robots->status());
        } elseif (self::blocksEveryone($text)) {
            $results[] = Result::warn('robots.txt shuts every search engine out (User-agent: * / Disallow: /)');
        }

        return Result::worst($results, "sitemap lists {$pages} ".($pages === 1 ? 'page' : 'pages').', robots.txt points to it');
    }

    /** Whether it lists /up, Laravel's health page. */
    private static function listsHealthPage(string $sitemap): bool
    {
        preg_match_all('~<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)~', $sitemap, $m);

        return array_filter($m[1], fn (string $url) => rtrim((string) parse_url($url, PHP_URL_PATH), '/') === '/up') !== [];
    }

    /** "User-agent: *" followed by "Disallow: /" in the same group. */
    public static function blocksEveryone(string $robots): bool
    {
        $all = false;
        foreach (preg_split('/\R/', $robots) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if (preg_match('/^User-agent:\s*(.+)$/i', $line, $m)) {
                $all = trim($m[1]) === '*';
            } elseif ($all && preg_match('/^Disallow:\s*\/\s*$/i', $line)) {
                return true;
            }
        }

        return false;
    }
}
