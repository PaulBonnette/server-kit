<?php

namespace PaulBonnette\ServerKit\Deploy;

use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * What deploy looks at after everything is in place ("Final checks"): the services and the database the site needs,
 * the extra ports, the certificate, where the domain points. Each result is [level, text, fix]: level is ok, bad or
 * warn, and the fix (when there is one) is the command that sorts it out. The site answering is SiteCheck's job.
 */
final class FinalChecks
{
    /** @var (callable(string, int): array<string, mixed>)|null  replaces the real TLS connection (tests) */
    public static $tls = null;

    /** Read-only, as the login user: is the web server, PHP-FPM, the app's database (and its login) and Redis working? */
    public static function services(Server $server): string
    {
        $web = Provision::webServer($server) === 'nginx' ? ['nginx', 'nginx'] : ['caddy', 'Caddy'];
        $script = <<<'SH'
        set +e
        asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }
        d=@PATH@
        [ -d "$d/current" ] && d="$d/current"
        unit() { if systemctl is-active -q "$1" 2>/dev/null; then echo "svc=$2|active"; else echo "svc=$2|stopped|$1"; fi; }
        envv() { asroot sed -n "s/^$1=//p" "$d/.env" 2>/dev/null | tail -1 | tr -d '"\r'; }
        unit @UNIT@ @LABEL@
        fpm=$(systemctl list-units 'php*-fpm.service' --no-legend 2>/dev/null | awk '{print $1}' | head -1)
        [ -n "$fpm" ] && unit "$fpm" PHP-FPM
        conn=$(envv DB_CONNECTION); host=$(envv DB_HOST); port=$(envv DB_PORT); name=$(envv DB_DATABASE); user=$(envv DB_USERNAME); pass=$(envv DB_PASSWORD)
        local=no; case "$host" in ""|127.0.0.1|localhost) local=yes ;; esac
        case "${conn:-sqlite}" in
          sqlite)
            f="$name"; [ -z "$f" ] && f="$d/database/database.sqlite"
            if asroot test -e "$f"; then echo "db=SQLite|ok"; else echo "db=SQLite|missing"; fi ;;
          pgsql)
            if [ "$local" = yes ]; then
              unit postgresql PostgreSQL
              if PGPASSWORD="$pass" psql -h 127.0.0.1 -p "${port:-5432}" -U "$user" -d "$name" -tAc 'select 1' >/dev/null 2>&1; then echo "db=PostgreSQL|ok"; else echo "db=PostgreSQL|failed"; fi
            fi ;;
          mysql|mariadb)
            if [ "$local" = yes ]; then
              if systemctl is-active -q mariadb 2>/dev/null; then unit mariadb MariaDB; else unit mysql MySQL; fi
              if MYSQL_PWD="$pass" mysql -h 127.0.0.1 -P "${port:-3306}" -u "$user" "$name" -e 'select 1' >/dev/null 2>&1; then echo "db=MySQL|ok"; else echo "db=MySQL|failed"; fi
            fi ;;
        esac
        red=$(asroot cat "$d/.env" 2>/dev/null | grep -cE '^(CACHE_STORE|CACHE_DRIVER|QUEUE_CONNECTION|SESSION_DRIVER)=redis')
        if [ "${red:-0}" -gt 0 ]; then case "$(envv REDIS_HOST)" in ""|127.0.0.1|localhost) if systemctl cat valkey-server >/dev/null 2>&1; then unit valkey-server Valkey; else unit redis-server Redis; fi ;; esac; fi
        exit 0
        SH;

        return str_replace(['@PATH@', '@UNIT@', '@LABEL@'], [escapeshellarg((string) $server->path), $web[0], $web[1]], $script);
    }

    /**
     * The script's lines as results.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function serviceResults(string $output, Server $server): array
    {
        $results = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^svc=([^|]+)\|active$/', $line, $m)) {
                $results[] = ['ok', "{$m[1]} is running", ''];
            } elseif (preg_match('/^svc=([^|]+)\|stopped\|(.+)$/', $line, $m)) {
                $results[] = ['bad', "{$m[1]} isn't running", "sudo systemctl start {$m[2]}  (on {$server->name}; then: composer server health {$server->name})"];
            } elseif (preg_match('/^db=([^|]+)\|ok$/', $line, $m)) {
                $results[] = ['ok', $m[1] === 'SQLite' ? 'SQLite database file is there' : "{$m[1]} database answers to the app's login", ''];
            } elseif (preg_match('/^db=([^|]+)\|failed$/', $line, $m)) {
                $results[] = ['bad', "{$m[1]} database refuses the app's login", "composer server deploy {$server->name}  (resets the user and password from .env)"];
            } elseif (preg_match('/^db=SQLite\|missing$/', $line)) {
                $results[] = ['bad', 'SQLite database file is missing', "composer server deploy {$server->name}  (makes it)"];
            }
        }

        return $results;
    }

    /** Read-only, as the login user: each program deploy registered (running? failed? restarting?) and the clock. */
    public static function pi(Server $server): string
    {
        $manifest = escapeshellarg(PythonDeploy::MANIFESTS.'/'.$server->name);

        return <<<SH
        set +e
        if [ ! -f {$manifest} ]; then echo "none=1"; else
          while read -r kind n; do
            case "\$kind" in
              service)
                state=\$(systemctl is-active "\$n" 2>/dev/null); restarts=\$(systemctl show -p NRestarts --value "\$n" 2>/dev/null)
                echo "unit=service|\$n|\$state|\${restarts:-0}" ;;
              timer)
                echo "unit=timer|\$n|\$(systemctl is-active "\$n" 2>/dev/null)|0" ;;
              oneshot)
                result=\$(systemctl show -p Result --value "\$n" 2>/dev/null)
                echo "unit=oneshot|\$n|\${result:-success}|0" ;;
            esac
          done < {$manifest}
        fi
        echo "clock=\$(timedatectl show -p NTPSynchronized --value 2>/dev/null)"
        exit 0
        SH;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function piResults(string $output, Server $server): array
    {
        $results = [];
        $logs = fn (string $n) => "composer server run {$server->name} -- journalctl -u {$n} -n 30 --no-pager";
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if ($line === 'none=1') {
                $results[] = ['warn', 'no programs are registered for this server yet', "composer server deploy {$server->name}"];
            } elseif (preg_match('/^unit=service\|([^|]+)\|([^|]*)\|(\d+)$/', $line, $m)) {
                if ($m[2] !== 'active') {
                    $results[] = ['bad', "{$m[1]} isn't running ({$m[2]})", $logs($m[1])];
                } elseif ((int) $m[3] >= 3) {
                    $results[] = ['warn', "{$m[1]} is running but has restarted {$m[3]} times: it keeps crashing", $logs($m[1])];
                } else {
                    $results[] = ['ok', "{$m[1]} is running", ''];
                }
            } elseif (preg_match('/^unit=timer\|([^|]+)\|([^|]*)\|/', $line, $m)) {
                $results[] = $m[2] === 'active' ? ['ok', "{$m[1]} is waiting for its next run", ''] : ['bad', "{$m[1]} isn't waiting for its next run ({$m[2]})", "composer server deploy {$server->name}  (starts it again)"];
            } elseif (preg_match('/^unit=oneshot\|([^|]+)\|([^|]*)\|/', $line, $m)) {
                $results[] = $m[2] === 'success' ? ['ok', "{$m[1]} last ran fine", ''] : ['bad', "{$m[1]} failed the last time it ran ({$m[2]})", $logs($m[1])];
            } elseif ($line === 'clock=no') {
                $results[] = ['warn', "the clock isn't synchronized (a Pi has no clock of its own: timers and certificates go wrong)", "composer server run {$server->name} -- timedatectl status"];
            } elseif ($line === 'clock=yes') {
                $results[] = ['ok', 'the clock is synchronized', ''];
            }
        }

        return $results;
    }

    /** A Pi's web page (pi-python-http): the URL it is meant to answer on, or null when the type has no page. */
    public static function pageUrl(Server $server): ?string
    {
        if (! in_array('http', (array) $server->setting('standards.services', []), true)) {
            return null;
        }
        $port = $server->setting('python.port');

        return 'http://'.($server->url !== null ? Provision::siteHost($server) : $server->host).($port === null || (int) $port === 80 ? '' : ':'.(int) $port).'/';
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    public static function pageResult(Server $server, string $url, ?int $code, int $ms): array
    {
        if ($code === null) {
            return ['bad', "{$url} doesn't answer", "composer server health {$server->name}  (says why)"];
        }

        return $code >= 200 && $code < 400
            ? ['ok', "{$url} answers {$code} in {$ms} ms", '']
            : ['bad', "{$url} answers {$code}", "composer server run {$server->name} -- journalctl -n 50 --no-pager"];
    }

    /** The port that sends visitors to https, when the URL asks for one (SERVER_KIT_n_URL=example.com:80,443). */
    public static function forwarderPort(Server $server): ?int
    {
        return $server->setting('app.http_redirect', false) && ! Provision::isPlain($server) ? (int) $server->setting('app.redirect_port', 80) : null;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    public static function forwarderResult(Server $server, int $port, ?int $code, string $location): array
    {
        $host = Provision::siteHost($server);
        if ($code === null) {
            return ['bad', "port {$port} doesn't answer, so visitors who type {$host} get nothing", "composer server setup {$server->name}  (opens it)"];
        }
        if (in_array($code, [301, 302, 307, 308], true) && str_starts_with(strtolower($location), 'https://')) {
            return ['ok', "port {$port} sends visitors to https ({$code})", ''];
        }

        return ['bad', "port {$port} answers {$code} instead of sending visitors to https", "composer server setup {$server->name}  (then deploy again)"];
    }

    /** Opens the TLS connection and reads the certificate. @return array<string, mixed> ok, issuer, expires (unix time) or error */
    public static function probe(string $host, int $port): array
    {
        if (self::$tls !== null) {
            return (self::$tls)($host, $port);
        }
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $stream = @stream_socket_client("ssl://{$host}:{$port}", $errno, $error, 8, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            return ['ok' => false, 'error' => trim((string) $error) ?: 'no answer'];
        }
        $cert = openssl_x509_parse(stream_context_get_params($stream)['options']['ssl']['peer_certificate'] ?? '');
        fclose($stream);

        return ['ok' => true, 'issuer' => (string) ($cert['issuer']['O'] ?? $cert['issuer']['CN'] ?? 'unknown'), 'expires' => (int) ($cert['validTo_time_t'] ?? 0)];
    }

    /**
     * @param  array<string, mixed>  $probe
     * @return array{0: string, 1: string, 2: string}
     */
    public static function certificateResult(Server $server, array $probe, int $port, int $now): array
    {
        $host = Provision::siteHost($server);
        if (! ($probe['ok'] ?? false)) {
            $error = (string) ($probe['error'] ?? '');
            $why = str_contains($error, 'verify failed') ? "its certificate isn't trusted (self-signed, or for another name)" : ($error !== '' ? $error : 'no answer');

            return ['bad', "no HTTPS certificate yet on {$host}:{$port}: {$why}", "composer server health {$server->name}  (says why)"];
        }
        $days = (int) floor(((int) $probe['expires'] - $now) / 86400);
        if ($days < 0) {
            return ['bad', "the certificate of {$host} expired ".abs($days).' days ago', "composer server health {$server->name}  (says why it isn't renewing)"];
        }
        if ((string) $server->setting('app.dns', '') === 'manual' && $days < 30) {
            return ['warn', "the certificate of {$host} runs out in {$days} days: manual DNS doesn't renew by itself", "composer server certificate {$server->name}"];
        }
        if ($days < 14) {
            return ['warn', "the certificate of {$host} runs out in {$days} days and hasn't renewed yet", "composer server health {$server->name}  (says why)"];
        }

        return ['ok', "https certificate valid, from {$probe['issuer']}, {$days} days left", ''];
    }

    /**
     * Where the domain points, as one result (null: nothing to say).
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function dnsResult(Server $server): ?array
    {
        $host = Provision::siteHost($server);
        if ($host === '' || ! $server->setting('app.dns_check', true)) {
            return null;
        }
        [$status, $found] = Dns::check($host, $server);

        return match ($status) {
            Dns::HERE, Dns::PROXIED => ['ok', "{$host} has a DNS record: ".implode(', ', $found), ''],
            Dns::NONE => ['bad', "{$host} has no valid A record", "add an A record for {$host} pointing to {$server->host}"],
            Dns::ELSEWHERE => ['warn', Dns::describe($status, $host, $found, $server), ''],
            default => null,
        };
    }
}
