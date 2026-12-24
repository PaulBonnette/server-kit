<?php

namespace PaulBonnette\ServerKit\Setup;

use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Is the server reached from the internet, or only inside a private network? Let's Encrypt can only check a domain
 * over port 443 when the internet can reach the server: behind a firewall the certificate has to come through the
 * DNS provider instead (SERVER_KIT_n_DNS). This is the question setup asks, and the words around it.
 */
final class Reach
{
    /** The answer to start on: a domain that points at a private address can't be reached from the internet. */
    public static function defaultFor(?array $addresses): string
    {
        return $addresses !== null && Dns::onlyPrivate($addresses) ? 'private' : 'internet';
    }

    /** The answer was given (SERVER_KIT_n_DNS is cloudflare, manual or none): don't ask, don't warn. */
    public static function decided(Server $server): bool
    {
        return (string) $server->setting('app.dns', '') !== '';
    }

    /** What to set where in Cloudflare, ahead of asking for the token. */
    public static function cloudflareSteps(string $domain, string $address): array
    {
        return [
            'In Cloudflare (the domain\'s DNS must be there):',
            "  1. DNS → Records: an A record  {$domain} → {$address} (this server's address)",
            '     Proxy status: DNS only (grey cloud). The orange cloud can\'t reach a private address.',
            '  2. My Profile → API Tokens → Create Token → the template "Edit zone DNS"',
            "     Zone Resources: Include → Specific zone → {$domain}",
            '  3. Create the token and copy it: Cloudflare shows it once.',
        ];
    }

    /** Letters, digits, - and _ only: what a Cloudflare token looks like. */
    public static function tokenLooksRight(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{20,100}$/', $token) === 1;
    }

    /** The two lines to point someone at when a certificate doesn't come and nothing says it is behind a firewall. */
    public static function behindFirewallHint(string $name): array
    {
        return [
            "If this server is behind a firewall, Let's Encrypt can't reach it. Answer the certificate question: composer server deploy {$name} (1 Cloudflare DNS, 2 manual DNS),",
            'or by hand in .env: SERVER_KIT_n_DNS=cloudflare and SERVER_KIT_n_DNS_TOKEN=…',
        ];
    }
}
