<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;
use Throwable;

/**
 * Local check: files that must never be public aren't. Bots ask for these all
 * day (/.env, /.git/config, a forgotten backup…), so this asks first, all at
 * once. A file only counts as exposed when what comes back looks like it (a
 * site that answers 200 with its own "not found" page is fine). Only the start
 * of each file is asked for, so a big backup isn't downloaded.
 *
 * Names are guesses; the public-files check looks in public/ itself.
 */
class Exposed extends Check
{
    private const ENV = '/^[A-Z][A-Z0-9_]*=/m';

    private const SQL = '/(CREATE TABLE|INSERT INTO|-- MySQL dump|-- MariaDB dump|PostgreSQL database dump)/';

    private const ZIP = "/^PK\x03\x04/";

    /** path => what the real file looks like */
    public const PATHS = [
        // the app's settings, and the copies editors and quick cp's leave
        '/.env' => self::ENV,
        '/.env.backup' => self::ENV,
        '/.env.bak' => self::ENV,
        '/.env.old' => self::ENV,
        '/.env.save' => self::ENV,
        '/.env~' => self::ENV,
        '/.env.local' => self::ENV,
        '/.env.production' => self::ENV,
        // the code's history
        '/.git/config' => '/^\[core\]/m',
        '/.git/HEAD' => '/^ref: refs\//',
        // the data: SQLite is a file in the app, and dumps and archives get left around
        '/database/database.sqlite' => "/^SQLite format 3\x00/",
        '/backup.sql' => self::SQL,
        '/dump.sql' => self::SQL,
        '/database.sql' => self::SQL,
        '/backup.zip' => self::ZIP,
        '/site.zip' => self::ZIP,
        // passwords and tokens
        '/auth.json' => '/"(github-oauth|gitlab-token|http-basic|bearer)"\s*:/',
        '/.vscode/sftp.json' => '/"(password|passphrase|privateKeyPath)"\s*:/',
        // logs, versions and the server's setup
        '/storage/logs/laravel.log' => '/^\[\d{4}-\d\d-\d\d[ T][\d:]+\S*\] \w+\.[A-Z]+:/m',
        '/composer.json' => '/"require"\s*:/',
        '/composer.lock' => '/"packages"\s*:\s*\[/',
        '/phpinfo.php' => '/phpinfo\(\)|PHP Version \d/',
        '/info.php' => '/phpinfo\(\)|PHP Version \d/',
        // Laravel's tools that must not be open in production
        '/_ignition/health-check' => '/"can_execute_commands"/',
        '/_debugbar/open' => '/"utime"\s*:/',
        '/telescope' => '/<title>[^<]*Telescope/i',
        '/horizon' => '/<title>[^<]*Horizon/i',
        '/log-viewer' => '/<title>[^<]*Log Viewer/i',
    ];

    public function name(): string { return 'exposed'; }

    public function category(): string { return 'security'; }

    public function group(): string { return 'website'; }

    public function applies(Server $server): bool
    {
        return Provision::webServer($server) !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Serve only the app's public/ folder, and change any password or key that could be downloaded";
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

        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (string $path) => \PaulBonnette\ServerKit\Setup\BasicAuth::apply($pool->as($path), $server)->timeout(8)->withoutRedirecting()
                ->withHeaders(['Range' => 'bytes=0-65535'])   // the start is enough to tell
                ->get($server->url.$path),
            array_keys(self::PATHS),
        ));

        $open = [];
        $silent = 0;
        foreach (self::PATHS as $path => $looksLike) {
            $response = $responses[$path] ?? null;
            if (! $response instanceof Response) {
                $silent++;

                continue;
            }
            if (in_array($response->status(), [200, 206], true) && preg_match($looksLike, $response->body())) {
                $open[] = $path;
            }
        }

        if ($open !== []) {
            return Result::fail('anyone can download '.implode(', ', $open), $open)
                ->withHint('The web server must serve only the app\'s public/ folder, and nothing private may be in it. Change any passwords or keys in those files: they may already be copied.');
        }
        if ($silent === count(self::PATHS)) {
            $first = $responses[array_key_first(self::PATHS)] ?? null;

            return Result::warn("{$server->url} did not answer".($first instanceof Throwable ? ': '.strtok($first->getMessage(), "\n") : ''));
        }

        return Result::ok(count(self::PATHS).' private files checked: none served');
    }
}
