<?php

namespace PaulBonnette\ServerKit\Servers;

use PaulBonnette\ServerKit\Firewall\FirewallPolicy;

/**
 * Does a domain point at the server? Looked up from this computer, in public
 * DNS, before Caddy is asked for a certificate: a domain pointing elsewhere
 * can never pass Let's Encrypt's check, and each failed try counts toward its
 * limit of 5 an hour.
 */
final class Dns
{
    public const HERE = 'here';             // the domain has the server's address

    public const ELSEWHERE = 'elsewhere';   // it points somewhere else

    public const NONE = 'none';             // no A or AAAA record

    public const PROXIED = 'proxied';       // Cloudflare's proxy (orange cloud) answers instead of the server

    public const UNKNOWN = 'unknown';       // couldn't look it up, or can't compare (the server is reached at a private address)

    /** Cloudflare's proxy addresses (cloudflare.com/ips). */
    private const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** Addresses that aren't the server's public face: LAN, VPN (Tailscale), loopback. */
    private const PRIVATE = [
        '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        'fc00::/7', 'fe80::/10', '::1/128',
    ];

    /** @var (callable(string): ?list<string>)|null  replaces real lookups (tests) */
    public static $resolver = null;

    /**
     * Where $domain points compared with the server's address.
     *
     * @return array{0: string, 1: list<string>} one of the constants, and the domain's addresses
     */
    public static function check(string $domain, Server $server): array
    {
        $found = self::resolve($domain);
        if ($found === null) {
            return [self::UNKNOWN, []];
        }
        if ($found === []) {
            return [self::NONE, []];
        }

        $server = FirewallPolicy::validAddress($server->host) ? [$server->host] : (self::resolve($server->host) ?? []);
        if ($server === [] || self::any($server, self::PRIVATE)) {
            return [self::UNKNOWN, $found];   // reached over the LAN or a VPN: its public address isn't known here
        }
        if (array_intersect(array_map('inet_pton', $found), array_map('inet_pton', $server)) !== []) {
            return [self::HERE, $found];
        }

        return [self::any($found, self::CLOUDFLARE) ? self::PROXIED : self::ELSEWHERE, $found];
    }

    /** Prints the server's own public IPv6 addresses, one line each: own6=2001:db8::9 */
    public static function own6Script(): string
    {
        return "ip -6 -o addr show scope global 2>/dev/null | awk '{sub(/\\/.*/, \"\", \$4); print \"own6=\" \$4}'";
    }

    /** @return list<string> what own6Script printed, without the ones for a LAN or VPN */
    public static function own6(string $output): array
    {
        preg_match_all('/^own6=(\S+)$/m', $output, $m);

        return array_values(array_filter($m[1], fn (string $ip) => FirewallPolicy::validAddress($ip) && ! self::any([$ip], self::PRIVATE)));
    }

    /**
     * One line for people, e.g. "example.com points to 198.51.100.4, not test (203.0.113.9)".
     *
     * @param  list<string>  $own  other addresses that are known to be this server's (its IPv6 ones)
     */
    public static function describe(string $status, string $domain, array $found, Server $server, array $own = []): string
    {
        $at = implode(', ', $found);
        $own = array_map(inet_pton(...), $own);   // one address can be written in several ways

        // Other addresses next to the server's (often an old AAAA record): Let's Encrypt may try those first.
        $others = array_values(array_filter(array_diff($found, [$server->host]), fn (string $ip) => ! in_array(@inet_pton($ip), $own, true)));
        $also = $status === self::HERE && $others !== [] && FirewallPolicy::validAddress($server->host)
            ? ' (also '.implode(', ', $others).": if that isn't this server too, remove it: Let's Encrypt tries IPv6 first)"
            : '';

        return match ($status) {
            self::HERE => "{$domain} → {$at}{$also}",
            self::NONE => "{$domain} has no DNS record yet: add an A record pointing to {$server->host}",
            self::PROXIED => "{$domain} goes through Cloudflare's proxy ({$at}): set its record to DNS only (grey cloud), or Let's Encrypt can't reach the server",
            self::ELSEWHERE => "{$domain} points to {$at}, not {$server->name} ({$server->host}): update its A record",
            default => "couldn't tell whether {$domain} points to {$server->name}".($found !== [] ? " (it points to {$at})" : ''),
        };
    }

    /** @return list<string>|null the name's A and AAAA addresses (CNAMEs followed); null if the lookup failed */
    public static function resolve(string $name): ?array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($name);
        }
        $records = @dns_get_record($name, DNS_A | DNS_AAAA);
        if ($records === false) {
            return null;
        }

        return array_values(array_unique(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records))));
    }

    /** Does the domain point only at private addresses (LAN, VPN)? Then nobody on the internet can reach the server by it. */
    public static function onlyPrivate(array $ips): bool
    {
        $ips = array_values($ips);

        return $ips !== [] && count(array_filter($ips, fn (string $ip) => self::any([$ip], self::PRIVATE))) === count($ips);
    }

    /** @param  list<string>  $ips */
    private static function any(array $ips, array $ranges): bool
    {
        foreach ($ips as $ip) {
            foreach ($ranges as $range) {
                if (FirewallPolicy::inRange($ip, $range)) {
                    return true;
                }
            }
        }

        return false;
    }
}
