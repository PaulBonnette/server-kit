<?php

namespace PaulBonnette\ServerKit\Deploy;

use PaulBonnette\ServerKit\LocalTime;

/**
 * What a visitor gets from the site, in one line, and why when it doesn't work.
 * The site is fetched from this computer; a certificate problem is explained
 * from Caddy's log on the server (its last try at getting one for the domain).
 */
final class SiteCheck
{
    /** Read-only: Caddy's latest certificate lines for $host in the last two hours (its last try), one caddy= line each. */
    public static function caddyLog(string $host): string
    {
        $h = escapeshellarg('"identifier":"'.$host.'"');

        return <<<SH
        l=\$( (sudo -n journalctl -u caddy --since '-2 hours' -o cat 2>/dev/null || journalctl -u caddy --since '-2 hours' -o cat 2>/dev/null) | grep -F {$h} | grep -E 'certificate obtained successfully|challenge failed|could not get certificate|obtaining certificate' | tail -4)
        printf '%s\n' "\$l" | sed 's/^/caddy=/'
        SH;
    }

    /**
     * What Caddy's last try says: ['ok'|'failed'|'trying'|'none', why]. The state
     * is the last line's; the reason the most telling error among the lines
     * ("challenge failed: Timeout during connect" beats "no solvers available").
     *
     * @param  string|list<string>  $lines
     * @return array{0: string, 1: string}
     */
    public static function certificate(string|array $lines): array
    {
        $entries = array_values(array_filter(array_map(fn ($l) => json_decode(trim((string) $l), true), (array) $lines), 'is_array'));
        if ($entries === []) {
            return ['none', ''];
        }
        $json = end($entries);
        $msg = (string) ($json['msg'] ?? '');
        $error = (string) ($json['error'] ?? '');
        foreach ($entries as $entry) {
            if (($entry['msg'] ?? '') === 'challenge failed' && ($entry['error'] ?? '') !== '') {
                $error = (string) $entry['error'];
            }
        }
        $when = isset($json['ts']) ? LocalTime::date('H:i', (int) $json['ts']) : '';

        if ($msg === 'certificate obtained successfully') {
            return ['ok', ''];
        }
        if ($msg === 'obtaining certificate') {
            return ['trying', ''];
        }

        $why = match (true) {
            str_contains($error, 'Timeout during connect') => "Let's Encrypt can't reach port 443 on the server (timed out). When the server's own firewall (ufw) allows 443, a firewall outside it is blocking: in DigitalOcean, Networking → Firewalls, allow HTTPS (TCP 443) from all IPv4 and IPv6",
            str_contains($error, 'Connection refused') => "Let's Encrypt's connection to port 443 was refused: is Caddy listening, and is another firewall rejecting it?",
            str_contains($error, '_acme-challenge') && (str_contains($error, 'NXDOMAIN') || str_contains($error, 'DNS problem')) => "Let's Encrypt didn't find the challenge record Caddy put in the DNS yet (DNS can be slow): Caddy keeps trying",
            preg_match('/authentication error|invalid request headers|unauthori[sz]ed|forbidden|\b(9109|10000)\b/i', $error) === 1 => "the DNS provider refused the token: make a new one with Zone → Zone → Read and Zone → DNS → Edit for this domain's zone, then composer server edit NAME --dns-token=THE_TOKEN  (and deploy again)",
            preg_match('/could not find (the )?zone|no zone|zone .*not found/i', $error) === 1 => "the DNS provider has no zone for this domain, or the token can't see it: the domain's DNS must be on that provider, and the token needs Zone → Zone → Read for it",
            str_contains($error, 'NXDOMAIN') || str_contains($error, 'DNS problem') => "Let's Encrypt can't find the domain in DNS: check its A record",
            str_contains($error, 'rateLimited') || str_contains($error, 'too many') => "Let's Encrypt's rate limit was hit: Caddy tries again later by itself",
            str_contains($error, 'no solvers available') => "Let's Encrypt couldn't check the domain over port 443",
            $error !== '' => mb_strimwidth($error, 0, 200, '…'),
            default => 'Caddy could not get one',
        };

        return ['failed', $why.($when !== '' ? " (last try {$when} UTC; Caddy keeps trying)" : '')];
    }

    /** A fetch error from this computer, in plain words: [is it a certificate problem, the line]. */
    public static function fetchError(string $message, ?string $url = null): array
    {
        $plain = $url !== null && str_starts_with($url, 'http://');   // plain http has no certificate to wait for
        $port = $url !== null ? (parse_url($url, PHP_URL_PORT) ?: ($plain ? 80 : 443)) : 443;

        return match (true) {
            ! $plain && (str_contains($message, 'cURL error 35') || str_contains($message, 'alert internal error')) => [true, 'no HTTPS certificate yet'],
            ! $plain && str_contains($message, 'cURL error 60') => [true, "its certificate isn't trusted (Caddy may have a test certificate while the real one fails)"],
            self::unreachable($message) => [false, "can't be reached: port {$port} doesn't answer from here. When the server's own firewall allows it, a firewall outside the server blocks it: open TCP {$port} at your hosting company (DigitalOcean: Networking → Firewalls)"],
            str_contains($message, 'cURL error 28') => [false, "doesn't answer (timed out)"],
            str_contains($message, 'cURL error 7') => [false, "refused the connection: nothing listening on port {$port}, or a firewall"],
            str_contains($message, 'cURL error 6') => [false, "the domain doesn't resolve"],
            default => [false, mb_strimwidth(strtok($message, "\n") ?: $message, 0, 160, '…')],
        };
    }

    /** No connection was made at all, which is a firewall or a wrong address, not a slow site ("Operation timed out"). */
    public static function unreachable(string $message): bool
    {
        return preg_match('/connection timed out|failed to connect to .*(timed out|timeout)/i', $message) === 1;
    }

    /** What to look at when nothing answers on the site's port: the server's own firewall, then the one outside it. */
    public static function unreachableHint(string $name, int $port): string
    {
        return "composer server health --server={$name} --check=firewall  (all well there? Then a firewall outside the server blocks it: open TCP {$port} at your hosting company; at DigitalOcean under Networking → Firewalls)";
    }

    /** For a check that couldn't fetch a page: whether the site answers at all is the http check's to say. */
    public static function askHttp(string $name): string
    {
        return "composer server health --server={$name} --check=http  (does the site itself answer?)";
    }

    /** PHP-FPM or Caddy was just reloaded and may need a moment: 502, 503 and 504 are worth asking again. */
    public static function worthAnotherTry(int $code): bool
    {
        return in_array($code, [502, 503, 504], true);
    }

    /** What an HTTP status means for a just-deployed app. */
    public static function status(int $code): string
    {
        return match (true) {
            $code >= 200 && $code < 400 => "answers {$code}",
            $code === 500 => 'answers 500: the app is there but fails (composer install, migrations and the rest aren\'t part of deploy yet)',
            $code === 502 || $code === 503 => "answers {$code}: Caddy can't reach PHP-FPM, or the app isn't installed",
            $code === 404 => 'answers 404: Caddy serves the folder, but there is no app in public/ yet',
            default => "answers {$code}",
        };
    }
}
