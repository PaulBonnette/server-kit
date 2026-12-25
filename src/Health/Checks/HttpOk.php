<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use Throwable;

/** Local check: the site answers 200 on SERVER_KIT_n_URL + app.http_path. */
class HttpOk extends Check
{
    public function name(): string { return 'http'; }

    public function category(): string { return 'laravel'; }

    public function group(): string { return 'website'; }

    public function applies(Server $server): bool
    {
        return $server->setting('app.http_path') !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Why: composer server run --server={$server->name} -- sudo journalctl -n 50  (the app's own log is in storage/logs)";
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($server->url === null) {
            return Result::warn("no domain set, so the site isn't checked")
                ->withHint("composer server edit {$server->name} --url=example.com");
        }
        $url = $server->url.'/'.ltrim((string) $server->setting('app.http_path'), '/');

        try {
            $start = microtime(true);
            $response = \PaulBonnette\ServerKit\Setup\BasicAuth::apply(Http::timeout(10), $server)->withoutRedirecting()->get($url);
            $ms = (int) round((microtime(true) - $start) * 1000);
        } catch (Throwable $e) {
            return Result::fail("{$url} did not answer: ".strtok($e->getMessage(), "\n"));
        }

        return $response->status() === 200
            ? Result::ok("{$url} 200 in {$ms} ms")
            : Result::fail("{$url} answered {$response->status()}");
    }
}
