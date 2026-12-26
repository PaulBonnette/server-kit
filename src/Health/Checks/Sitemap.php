<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Links\SitemapSetup;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;
use Throwable;

/**
 * Search engines can find the site's pages. robots.txt is there,
 * doesn't shut every search engine out, and names a sitemap; the sitemap
 * answers with a list of pages. Search engines ask for /sitemap.xml whether or
 * not there is one, so a missing one shows up as 404s in the access log.
 * It is made every night by spatie/laravel-sitemap (composer server sitemap), so one that is over a week old means
 * the job doesn't run. A site that makes its own turns that part off: app.sitemap_package = false.
 * The addresses in it are looked at without opening them: on this site, once each, none private or shut out by robots.txt.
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
        if (! self::wantsPackage($server)) {
            return null;
        }
        $path = escapeshellarg((string) $server->path);
        $user = escapeshellarg(Provision::appUser($server));

        return <<<SH
        d={$path}; if asroot test -d "\$d/current"; then d="\$d/current"; fi
        if asroot test -f "\$d/artisan"; then
          echo "sitemap_package=\$(asroot test -d "\$d/vendor/spatie/laravel-sitemap" && echo yes || echo no)"
          echo "sitemap_made=\$(asroot stat -c %Y "\$d/public/sitemap.xml" 2>/dev/null)"
          echo "sitemap_now=\$(date +%s)"
          # As the app's own user, so nothing in its folder becomes root's. No answer: not known.
          jobs=\$(asroot sudo -n -u {$user} sh -c 'cd "\$1" && php artisan schedule:list --no-ansi' _ "\$d" 2>/dev/null) && [ -n "\$jobs" ] \
            && echo "sitemap_job=\$(printf '%s' "\$jobs" | grep -qi sitemap && echo yes || echo no)"
        fi
        SH;
    }

    /** Not for a site behind a password (a staging copy): search engines can't see it, nor can the package. */
    private static function wantsPackage(Server $server): bool
    {
        return (bool) $server->setting('app.sitemap_package', true)
            && (string) $server->setting('app.basic_auth', '') === ''
            && $server->path !== null && $server->url !== null;
    }

    /** What is wrong with how it is made, or null: no package, no file yet, or an old one. */
    private static function making(Server $server, ?Output $output): ?Result
    {
        $p = $output?->pairs() ?? [];
        if (! self::wantsPackage($server) || ! isset($p['sitemap_package'])) {
            return null;
        }
        $command = "composer server sitemap {$server->name}";
        if ($p['sitemap_package'] !== 'yes') {
            return Result::warn("spatie/laravel-sitemap isn't installed, so nothing keeps the sitemap up to date")
                ->withHint("Run: {$command}  (adds it and a nightly job, asking first)\nThis site makes its own sitemap? Then set 'app' => ['sitemap_package' => false] in config/server-kit.php");
        }
        if (($p['sitemap_job'] ?? '') === 'no') {
            return Result::fail('no job makes the sitemap: it is not in the schedule (php artisan schedule:list)')
                ->withHint("Run: {$command}  (adds the nightly job, asking first)\nThen: composer server deploy {$server->name}  (puts it on the server)");
        }
        $made = (int) ($p['sitemap_made'] ?? 0);
        if ($made === 0) {
            return Result::warn('no sitemap made yet: the nightly job makes public/sitemap.xml')
                ->withHint("Run: {$command}  (makes it now)");
        }
        $days = intdiv(max(0, (int) ($p['sitemap_now'] ?? time()) - $made), 86400);
        $limit = max(1, (int) $server->setting('app.sitemap_days', 7));

        return $days < $limit ? null : Result::fail("the sitemap is {$days} days old: its nightly job doesn't run, or fails")
            ->withHint("Run: {$command}  (makes it now, or says why it can't)\nWhy: composer server run {$server->name} -- 'cd {$server->path} && php artisan schedule:list'  (sitemap:generate must be in the list)");
    }

    /** ", made 5 hours ago", or '' when that isn't known. */
    private static function made(?Output $output): string
    {
        $p = $output?->pairs() ?? [];
        if ((int) ($p['sitemap_made'] ?? 0) === 0) {
            return '';
        }
        $hours = intdiv(max(0, (int) ($p['sitemap_now'] ?? time()) - (int) $p['sitemap_made']), 3600);

        return $hours < 48 ? ", made {$hours}h ago" : ', made '.intdiv($hours, 24).' days ago';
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

        $making = self::making($server, $output);
        $results = $making === null ? [] : [$making];
        $body = $sitemap->successful() ? $sitemap->body() : '';
        $pages = preg_match('/<(urlset|sitemapindex)\b/', $body) ? preg_match_all('/<loc>/', $body) : null;
        if ($pages === null) {
            $missing = Result::fail('no sitemap: '.($named ?? '/sitemap.xml').' answered '.$sitemap->status());
            if ($making === null) {   // else its advice makes one
                $missing = $missing->withHint($sitemap->status() === 404
                    ? "Run: composer server sitemap {$server->name}  (adds spatie/laravel-sitemap and a nightly job, asking first)"
                    : 'See why '.($named ?? '/sitemap.xml').' answers '.$sitemap->status().': it must be a list of the site\'s pages.');
            }
            $results[] = $missing;
        } elseif ($named === null && $text !== null) {
            $results[] = Result::warn("robots.txt doesn't name the sitemap")
                ->withHint("Add this line to public/robots.txt: Sitemap: {$server->url}/sitemap.xml");
        }
        $results = [...$results, ...self::addresses($server, $body, (string) $text)];
        if ($text === null) {
            $results[] = Result::warn('no robots.txt: /robots.txt answered '.$robots->status());
        } elseif (self::blocksEveryone($text)) {
            $results[] = Result::warn('robots.txt shuts every search engine out (User-agent: * / Disallow: /)');
        }

        return Result::worst($results, "sitemap lists {$pages} ".($pages === 1 ? 'page' : 'pages').self::made($output).', robots.txt points to it');
    }

    /** Pages for people who log in, or for the site's owner. */
    private const PRIVATE = '~^/(login|logout|admin|dashboard|forgot-password|reset-password|horizon|telescope|pulse|nova)(/|$)~i';

    /**
     * What is wrong with the addresses it lists, seen without opening one: broken-links does that every night.
     *
     * @return list<Result>
     */
    private static function addresses(Server $server, string $body, string $robots): array
    {
        preg_match_all('~<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)~', $body, $m);
        $urls = array_map(fn (string $url) => html_entity_decode($url, ENT_QUOTES | ENT_XML1), $m[1]);
        $site = strtolower((string) preg_replace('~^(https?://[^/]+).*$~i', '$1', (string) $server->url));
        $path = fn (string $url) => (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $some = function (array $list): string {
            $list = array_values(array_unique($list));

            return implode(', ', array_slice($list, 0, 3)).(count($list) > 3 ? ' and '.(count($list) - 3).' more' : '');
        };
        $leaveOut = 'Leave them out where the sitemap is made (belongs() in '.SitemapSetup::COMMAND."), deploy, then make it again: composer server sitemap {$server->name}";
        $results = [];

        $elsewhere = array_filter($urls, fn (string $url) => preg_match('~^'.preg_quote($site, '~').'(/|\?|$)~i', $url) !== 1);
        if ($elsewhere !== []) {
            $results[] = Result::fail('the sitemap lists addresses that are not on '.$site.': '.$some($elsewhere))
                ->withHint("Run: composer server env {$server->name}  (in the editor set APP_URL={$site})\nThen make it again: composer server sitemap {$server->name}");
        }
        if (str_contains($body, '<sitemapindex')) {
            return $results;   // it lists other sitemaps, not pages
        }
        if (count($urls) > 50000) {
            $results[] = Result::fail('the sitemap lists '.count($urls).' pages: search engines read 50000 of one file')
                ->withHint('Split it where it is made: maxTagsPerSitemap() of spatie/laravel-sitemap does that.');
        }
        $twice = array_keys(array_filter(array_count_values($urls), fn (int $n) => $n > 1));
        if ($twice !== []) {
            $results[] = Result::fail('the sitemap lists the same address twice: '.$some(array_map($path, $twice)))->withHint($leaveOut);
        }
        $paths = array_map($path, $urls);
        if (array_filter($paths, fn (string $p) => rtrim($p, '/') === '/up') !== []) {
            $results[] = Result::fail("the sitemap lists /up, Laravel's health page: it is not for visitors or search engines")
                ->withHint("Leave /up out where the sitemap is made. Made from the app's routes? With the routes cached, as on the server, a route without a name gets one that starts with generated:: so leave those out.");
        }
        $private = array_filter($paths, fn (string $p) => preg_match(self::PRIVATE, $p) === 1);
        if ($private !== []) {
            $results[] = Result::fail('the sitemap lists private pages: '.$some($private))->withHint($leaveOut);
        }
        $rules = self::blocksEveryone($robots) ? [] : self::rules($robots);   // shut out altogether is said below
        $blocked = $rules === [] ? [] : array_filter($urls, fn (string $url) => self::isBlocked($rules, $path($url).(($q = parse_url($url, PHP_URL_QUERY)) ? "?{$q}" : '')));
        if ($blocked !== []) {
            $results[] = Result::fail('the sitemap lists pages that robots.txt tells search engines to skip: '.$some(array_map($path, $blocked)))
                ->withHint('Take the Disallow line out of robots.txt if they may be found. If not: '.lcfirst($leaveOut));
        }

        return $results;
    }

    /** What robots.txt says to every search engine ("User-agent: *"). @return array<string, bool> pattern => may be read */
    private static function rules(string $robots): array
    {
        $rules = [];
        $forAll = $inAgents = false;
        foreach (preg_split('/\R/', $robots) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*/', '', $line));
            if (preg_match('/^User-agent:\s*(.+)$/i', $line, $m)) {
                $forAll = ($inAgents && $forAll) || trim($m[1]) === '*';   // several names in a row share their rules
                $inAgents = true;
            } elseif (preg_match('/^(Allow|Disallow):\s*(\S*)/i', $line, $m)) {
                $inAgents = false;
                if ($forAll && $m[2] !== '') {
                    $rules[$m[2]] = strcasecmp($m[1], 'Allow') === 0;
                }
            }
        }

        return $rules;
    }

    /** The longest rule that fits decides, and Allow wins a tie, as search engines do it. @param  array<string, bool>  $rules */
    private static function isBlocked(array $rules, string $address): bool
    {
        $best = -1;
        $allowed = true;
        foreach ($rules as $pattern => $may) {
            $pattern = (string) $pattern;
            $regex = '~^'.str_replace(['\*', '\$'], ['.*', '$'], preg_quote($pattern, '~')).'~';
            if (preg_match($regex, $address) === 1 && (strlen($pattern) > $best || (strlen($pattern) === $best && $may))) {
                $best = strlen($pattern);
                $allowed = $may;
            }
        }

        return ! $allowed;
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
