<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;
use Throwable;

/**
 * Local check: files that must never be public aren't. Bots ask for these all
 * day (/.git/config, /.env…), so this asks first. A file only counts as exposed
 * when what comes back looks like it (a site that answers 200 with its own
 * "not found" page is fine).
 */
class Exposed extends Check
{
    /** path => what the real file looks like */
    public const PATHS = [
        '/.env' => '/^[A-Z][A-Z0-9_]*=/m',
        '/.env.backup' => '/^[A-Z][A-Z0-9_]*=/m',
        '/.env.production' => '/^[A-Z][A-Z0-9_]*=/m',
        '/.git/config' => '/^\[core\]/m',
        '/.git/HEAD' => '/^ref: refs\//',
        '/storage/logs/laravel.log' => '/^\[\d{4}-\d\d-\d\d[ T][\d:]+\S*\] \w+\.[A-Z]+:/m',
        '/composer.json' => '/"require"\s*:/',
    ];

    public function name(): string { return 'exposed'; }

    public function category(): string { return 'security'; }

    public function applies(Server $server): bool
    {
        return Provision::webServer($server) !== null;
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
        $open = [];
        foreach (self::PATHS as $path => $looksLike) {
            try {
                $response = Http::timeout(8)->withoutRedirecting()->get($server->url.$path);
            } catch (Throwable $e) {
                return Result::warn("{$server->url} did not answer: ".strtok($e->getMessage(), "\n"));
            }
            if ($response->status() === 200 && preg_match($looksLike, $response->body())) {
                $open[] = $path;
            }
        }

        if ($open !== []) {
            return Result::fail('anyone can download '.implode(', ', $open), $open)
                ->withHint('The web server must serve only the app\'s public/ folder. Change any passwords or keys in those files: they may already be copied.');
        }

        return Result::ok(count(self::PATHS).' private files checked: none served');
    }
}
