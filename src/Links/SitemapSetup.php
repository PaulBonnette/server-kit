<?php

namespace PaulBonnette\ServerKit\Links;

/**
 * What a Laravel project needs to make its own sitemap every night: spatie/laravel-sitemap, a small command that
 * uses it (the project's to change), its schedule, and the lines in .gitignore and robots.txt. Used by server:sitemap.
 */
final class SitemapSetup
{
    public const PACKAGE = 'spatie/laravel-sitemap';

    /** The command below is written for version 8 (PHP 8.4 and up). */
    public const VERSION = '^8.0';

    public const COMMAND = 'app/Console/Commands/GenerateSitemap.php';

    public function __construct(private readonly string $dir) {}

    /** Whether composer.json has the package where production gets it (not require-dev). */
    public function hasPackage(): bool
    {
        $composer = json_decode((string) @file_get_contents("{$this->dir}/composer.json"), true);

        return isset($composer['require'][self::PACKAGE]);
    }

    /** A sitemap:generate command, server-kit's or the project's own. */
    public function hasCommand(): bool
    {
        return $this->mentions('sitemap:generate', ['app', 'routes'], signature: true);
    }

    public function isScheduled(): bool
    {
        return $this->mentions('sitemap:generate', ['routes', 'bootstrap', 'app/Console/Kernel.php', 'app/Providers']);
    }

    /** What is still to be done, in words. @return list<string> */
    public function missing(): array
    {
        return array_values(array_filter([
            $this->hasPackage() ? null : 'add the package '.self::PACKAGE.' (composer require)',
            $this->hasCommand() ? null : 'add '.self::COMMAND.' (php artisan sitemap:generate; yours to change)',
            $this->isScheduled() ? null : 'run it every night at 03:00 (routes/console.php)',
            $this->ignored() ? null : 'keep public/sitemap.xml out of git (.gitignore)',
            $this->named() ? null : 'name it in public/robots.txt',
        ]));
    }

    /** Write the files (the package is Composer's work). Null, or what couldn't be written. */
    public function write(string $url): ?string
    {
        if (! $this->hasCommand() && ! $this->put(self::COMMAND, self::commandText())) {
            return self::COMMAND;
        }
        if (! $this->isScheduled() && ! $this->schedule()) {
            return 'routes/console.php';
        }
        if (! $this->ignored() && ! $this->append('.gitignore', '/public/sitemap.xml')) {
            return '.gitignore';
        }
        if (! $this->named() && ! $this->append('public/robots.txt', 'Sitemap: '.rtrim($url, '/').'/sitemap.xml', blank: true)) {
            return 'public/robots.txt';
        }

        return null;
    }

    private function ignored(): bool
    {
        return preg_match('~^/?public/(sitemap\*?\.xml|\*\.xml)\s*$~m', $this->read('.gitignore')) === 1;
    }

    /** robots.txt names a sitemap, or there is no such file (a route makes it, or the health check says so). */
    private function named(): bool
    {
        return ! is_file("{$this->dir}/public/robots.txt") || preg_match('/^\s*Sitemap:/mi', $this->read('public/robots.txt')) === 1;
    }

    private function schedule(): bool
    {
        $text = $this->read('routes/console.php');
        if (trim($text) === '') {
            $text = "<?php\n";
        }
        $use = 'use Illuminate\Support\Facades\Schedule;';
        if (! str_contains($text, $use)) {
            // After the last use line, or else after <?php (and its declare line).
            $text = preg_match_all('/^use [^;(]+;[ \t]*$/m', $text, $m, PREG_OFFSET_CAPTURE) > 0
                ? substr_replace($text, "\n{$use}", end($m[0])[1] + strlen(rtrim(end($m[0])[0])), 0)
                : (string) preg_replace('/^<\?php\s*?(\R\s*declare\([^;]*;)?[ \t]*(?=\R|$)/', "$0\n\n{$use}", $text, 1);
        }

        return $this->put('routes/console.php', rtrim($text)."\n\n// public/sitemap.xml, for search engines (set up by composer server sitemap).\nSchedule::command('sitemap:generate')->dailyAt('03:00');\n");
    }

    /** @param  list<string>  $places  folders and files of the project */
    private function mentions(string $text, array $places, bool $signature = false): bool
    {
        foreach ($places as $place) {
            $path = "{$this->dir}/{$place}";
            $files = is_dir($path)
                ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS))
                : (is_file($path) ? [new \SplFileInfo($path)] : []);
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                // Comments don't count, and Schedule::command('sitemap:generate') isn't the command itself.
                $code = (string) preg_replace('~^\s*(//|#|\*|/\*).*$~m', '', (string) file_get_contents($file->getPathname()));
                $found = preg_quote($text, '/');
                if (preg_match($signature
                    ? "/(signature\s*=\s*|AsCommand\(\s*(name:\s*)?|Artisan::command\(\s*)['\"]{$found}/"
                    : "/(?<!Artisan::)(command|call|exec)\(\s*['\"][^'\"]*{$found}/", $code) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function read(string $file): string
    {
        return (string) @file_get_contents("{$this->dir}/{$file}");
    }

    private function append(string $file, string $line, bool $blank = false): bool
    {
        $text = rtrim($this->read($file), "\r\n");

        return $this->put($file, ($text === '' ? '' : $text.($blank ? "\n\n" : "\n"))."{$line}\n");
    }

    private function put(string $file, string $text): bool
    {
        $path = "{$this->dir}/{$file}";
        is_dir(dirname($path)) || @mkdir(dirname($path), 0755, true);

        return @file_put_contents($path, $text) !== false;
    }

    private static function commandText(): string
    {
        return <<<'PHP'
        <?php

        namespace App\Console\Commands;

        use GuzzleHttp\Exception\RequestException;
        use Illuminate\Console\Command;
        use Illuminate\Support\Facades\Http;
        use Spatie\Crawler\Crawler;
        use Spatie\Crawler\CrawlProgress;
        use Spatie\Crawler\CrawlResponse;
        use Spatie\Sitemap\SitemapGenerator;
        use Spatie\Sitemap\Tags\Url;
        use Throwable;

        /**
         * Makes public/sitemap.xml by visiting the site (APP_URL) and following its links, and saves the links that are
         * broken in storage/app/broken-links.json, for composer server health. It runs every night (routes/console.php).
         * Added by composer server sitemap, and yours to change: leave pages out in belongs().
         */
        class GenerateSitemap extends Command
        {
            protected $signature = 'sitemap:generate';

            protected $description = 'Make public/sitemap.xml from the pages the site links to, and note its broken links';

            public function handle(): int
            {
                $site = (string) config('app.url');
                $visited = 0;
                $failed = [];   // address => the page that links to it
                // An error is then always reported below, also when the error page says noindex.
                config(['sitemap.guzzle_options.http_errors' => true]);

                $sitemap = SitemapGenerator::create($site)
                    ->configureCrawler(function (Crawler $crawler) use (&$failed): void {
                        $crawler->onFailed(function (string $url, RequestException $why, CrawlProgress $progress, ?string $page = null) use (&$failed): void {
                            $failed[$url] = $page;
                        });
                    })
                    ->hasCrawled(function (Url $url, ?CrawlResponse $page = null) use (&$visited): ?Url {
                        $visited++;

                        return $this->belongs($url->url, $page) ? $url : null;
                    })
                    ->getSitemap();
                $pages = count($sitemap->getTags());
                if ($pages === 0) {
                    $this->error("No pages found at {$site}, so public/sitemap.xml was left as it is. Check that the site answers and that APP_URL is right.");

                    return self::FAILURE;
                }

                $sitemap->writeToFile(public_path('sitemap.xml'));
                $broken = $this->broken($site, $failed);
                file_put_contents(storage_path('app/broken-links.json'), json_encode(['checked' => time(), 'pages' => $visited, 'broken' => $broken], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
                $this->info("public/sitemap.xml lists {$pages} ".($pages === 1 ? 'page' : 'pages').'; broken links: '.(count($broken) ?: 'none').'.');

                return self::SUCCESS;
            }

            /** Pages that work, except redirects, downloads, private ones and those that ask search engines to stay away (noindex). */
            private function belongs(string $url, ?CrawlResponse $page): bool
            {
                return $page !== null
                    && $page->status() === 200
                    && ! $page->wasRedirected()
                    && preg_match('~^/(up|login|logout|admin|dashboard|forgot-password|reset-password|horizon|telescope|pulse|nova)(/|$)~', (string) parse_url($url, PHP_URL_PATH)) !== 1
                    && str_contains((string) $page->header('Content-Type'), 'text/html')
                    && ! str_contains((string) $page->header('X-Robots-Tag'), 'noindex')
                    && preg_match('/<meta[^>]+name=["\']robots["\'][^>]*noindex/i', $page->body()) !== 1;
            }

            /**
             * The site's own addresses that still fail when asked again: one slow answer is no broken link, and neither
             * is a page that only needs a login (401, 403) or asks to slow down (429).
             *
             * @param  array<string, ?string>  $failed
             * @return list<array{url: string, status: int, page: ?string}>
             */
            private function broken(string $site, array $failed): array
            {
                $broken = [];
                foreach (array_slice($failed, 0, 200, true) as $url => $page) {
                    if (parse_url($url, PHP_URL_HOST) !== parse_url($site, PHP_URL_HOST)) {
                        continue;
                    }
                    try {
                        $status = Http::timeout(10)->get($url)->status();
                    } catch (Throwable) {
                        $status = 0;   // no answer
                    }
                    if ($status === 0 || ($status >= 400 && ! in_array($status, [401, 403, 429], true))) {
                        $broken[] = ['url' => $url, 'status' => $status, 'page' => $page];
                    }
                }

                return $broken;
            }
        }

        PHP;
    }
}
