<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Deploy\SiteCheck;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Probes;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * Part of leaked-secrets. Local check: files that must never be public aren't. Bots ask for these all
 * day (/.env, /.git/config, a forgotten backup…), so this asks first, all at
 * once. A file only counts as exposed when what comes back looks like it (a
 * site that answers 200 with its own "not found" page is fine). Only the start
 * of each file is asked for, so a big backup isn't downloaded.
 *
 * The list is Probes; a project adds its own with `composer server probes`.
 * Names are guesses; PublicFiles looks in public/ itself.
 */
class Exposed extends Check
{
    public function name(): string
    {
        return 'exposed';
    }

    public function category(): string
    {
        return 'security';
    }

    public function group(): string
    {
        return 'website';
    }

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

        $paths = array_keys(Probes::for($server));
        ['open' => $open, 'silent' => $silent, 'error' => $error] = Probes::ask($server, $paths);

        if ($open !== []) {
            return Result::fail('anyone can download '.implode(', ', $open), $open)
                ->withHint('The web server must serve only the app\'s public/ folder, and nothing private may be in it. Change any passwords or keys in those files: they may already be copied.');
        }
        if ($silent === count($paths)) {
            return Result::warn("{$server->url} did not answer".($error !== null ? ": {$error}" : ''))
                ->withHint(SiteCheck::askHttp($server->name));
        }

        return Result::ok(count($paths).' private files checked: none served');
    }
}
