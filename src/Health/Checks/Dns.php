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
 * The site's domain (SERVER_KIT_n_URL) points at this server in public DNS (asked
 * from this computer), and its www. counterpart too if it has a record. An IPv6
 * record must be one of the server's own addresses, which only the server knows. Catches a
 * rebuilt server with a new address, an A record never updated, or
 * Cloudflare's proxy switched on, before certificates start failing.
 */
class Dns extends Check
{
    public function name(): string
    {
        return 'dns';
    }

    public function category(): string
    {
        return 'web';
    }

    public function applies(Server $server): bool
    {
        return Provision::siteHost($server) !== '';
    }

    public function advice(Server $server): ?string
    {
        return "Check the domain's records where you manage its DNS: they must give this server's address";
    }

    public function command(Server $server): ?string
    {
        return Lookup::own6Script();
    }

    public function asksAround(): bool
    {
        return true;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $host = Provision::siteHost($server);
        $own = Lookup::own6($output->text ?? '');
        $results = [self::point($host, $server, $own)];

        // www. only matters once it has a record: then it must point here too.
        $alias = Provision::alias($host);
        if ($alias !== null && (Lookup::resolve($alias) ?? []) !== []) {
            $results[] = self::point($alias, $server, $own);
        }

        $ok = implode(', ', array_map(fn (Result $r) => $r->message, array_filter($results, fn (Result $r) => $r->status === Status::Ok)));

        return Result::worst($results, $ok);
    }

    /** @param  list<string>  $own */
    private static function point(string $name, Server $server, array $own): Result
    {
        [$status, $found] = Lookup::check($name, $server);
        $text = Lookup::describe($status, $name, $found, $server, $own);

        return match ($status) {
            Lookup::HERE => str_contains($text, '(also ') ? Result::warn($text) : Result::ok($text),
            Lookup::UNKNOWN => Result::skip($text),
            // 'dns_check' => false: deploy serves the domain wherever it points (a load balancer in front).
            default => Result::fail($text)->withHint($server->setting('app.dns_check', true)
                ? "Then: composer server deploy --server={$server->name}  (puts {$name} back in Caddy)"
                : 'Point the domain at this server, unless something in front of it is meant to have that address'),
        };
    }
}
