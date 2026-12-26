<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\BasicAuth;
use Throwable;

/**
 * Local check, for a server with SERVER_KIT_n_BASIC_AUTH: the site refuses a visitor without the password, and lets
 * in one with it. Either failing means setup or deploy hasn't put the password on the server yet (or someone took it off).
 */
class BasicAuthCheck extends Check
{
    public function name(): string
    {
        return 'basic-auth';
    }

    public function category(): string
    {
        return 'laravel';
    }

    public function group(): string
    {
        return 'website';
    }

    public function applies(Server $server): bool
    {
        return BasicAuth::credentials($server) !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Put it on the server: composer server setup {$server->name}";
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (($problem = BasicAuth::problem($server)) !== null) {
            return Result::fail($problem);
        }
        if ($server->url === null) {
            return Result::skip('no domain set, so the site is not asked');
        }
        $url = $server->url.'/';

        try {
            $without = Http::timeout(10)->withoutRedirecting()->get($url);
            $with = BasicAuth::apply(Http::timeout(10), $server)->withoutRedirecting()->get($url);
        } catch (Throwable $e) {
            return Result::warn("{$url} did not answer: ".strtok($e->getMessage(), "\n"));
        }

        if ($without->status() !== 401) {
            return Result::fail("anyone can open {$url} without the password (it answered {$without->status()})")
                ->withHint("The password is in .env but not on the server yet: composer server setup {$server->name}");
        }
        if ($with->status() === 401) {
            return Result::fail("the password in .env is not the one the server asks for ({$url} answered 401 to it)")
                ->withHint("Put the one from .env on the server: composer server setup {$server->name}");
        }

        return Result::ok("{$url} asks for a password ({$with->status()} with it)");
    }
}
