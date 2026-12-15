<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Dns as Lookup;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * Local check: the site's domain (SERVER_KIT_n_URL) points at this server in
 * public DNS, and its www. counterpart too if it has a record. Catches a
 * rebuilt server with a new address, an A record never updated, or
 * Cloudflare's proxy switched on, before certificates start failing.
 */
class Dns extends Check
{
    public function name(): string { return 'dns'; }

    public function category(): string { return 'web'; }

    public function applies(Server $server): bool
    {
        return Provision::siteHost($server) !== '' && $server->setting('app.dns_check', true);
    }

    public function advice(Server $server): ?string
    {
        return "Check the domain's records where you manage its DNS: they must give this server's address";
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $host = Provision::siteHost($server);
        $results = [self::point($host, $server)];

        // www. only matters once it has a record: then it must point here too.
        $alias = Provision::alias($host);
        if ($alias !== null && (Lookup::resolve($alias) ?? []) !== []) {
            $results[] = self::point($alias, $server);
        }

        $ok = implode(', ', array_map(fn (Result $r) => $r->message, array_filter($results, fn (Result $r) => $r->status === Status::Ok)));

        return Result::worst($results, $ok);
    }

    private static function point(string $name, Server $server): Result
    {
        [$status, $found] = Lookup::check($name, $server);
        $text = Lookup::describe($status, $name, $found, $server);

        return match ($status) {
            Lookup::HERE => str_contains($text, '(also ') ? Result::warn($text) : Result::ok($text),
            Lookup::UNKNOWN => Result::skip($text),
            default => Result::fail($text)->withHint("Then: composer server deploy --server={$server->name}  (puts {$name} back in Caddy)"),
        };
    }
}
