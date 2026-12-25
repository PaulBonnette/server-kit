<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * Caddy, seen from the server: running, restarted by systemd if it stops, serving
 * the domain, holding a certificate for it (and for its www. counterpart when that
 * is in the Caddyfile) with enough days left, and no failed attempts to get or
 * renew one in the last day. Unlike `certificate` this works when the site can't
 * be reached from your machine, and it catches renewals failing before the days
 * run low.
 */
class Caddy extends Check
{
    /** Caddy's home: certificates are under it, wherever XDG_DATA_HOME puts them. */
    private const HOME = '/var/lib/caddy';

    public function name(): string { return 'caddy'; }

    public function category(): string { return 'web'; }

    public function applies(Server $server): bool
    {
        return in_array('caddy', (array) $server->setting('standards.services', []), true);
    }

    public function advice(Server $server): ?string
    {
        return "Why: composer server run --server={$server->name} -- sudo journalctl -u caddy -n 30";
    }

    public function command(Server $server): ?string
    {
        $names = implode(' ', array_map([self::class, 'arg'], self::names($server)));
        $home = self::arg(self::HOME);
        $provider = Provision::dnsChallenge($server);
        $dns = $provider === null ? '' : <<<DNS
        echo "dns_module=\$(caddy list-modules 2>/dev/null | grep -cx '".Provision::DNS_PROVIDERS[$provider]['module']."' || true)"
        echo "dns_token=\$(asroot grep -c '^".Provision::DNS_PROVIDERS[$provider]['variable']."=.' ".Provision::DNS_TOKEN_FILE." 2>/dev/null || true)"
        echo "dns_mode=\$(asroot stat -c '%a %U:%G' ".Provision::DNS_TOKEN_FILE." 2>/dev/null)"
        echo "caddy_version=\$(caddy version 2>/dev/null | awk '{print \$1}' | sed 's/^v//')"
        echo "default_version=\$([ -x /usr/bin/caddy.default ] && /usr/bin/caddy.default version 2>/dev/null | awk '{print \$1}' | sed 's/^v//')"
        DNS;

        return <<<SH
        command -v caddy >/dev/null || { echo "installed=no"; exit 0; }
        echo "state=\$(bus systemctl is-active caddy 2>/dev/null)"
        echo "restart=\$(bus systemctl show -p Restart --value caddy 2>/dev/null)"
        echo "now=\$(date +%s)"
        command -v nginx >/dev/null && echo "other=\$(bus systemctl is-active nginx 2>/dev/null)" || echo "other=no"
        {$dns}
        [ -n "{$names}" ] || exit 0
        echo "access_log=\$(cat /etc/caddy/Caddyfile /etc/caddy/sites/*.caddy 2>/dev/null | grep -c 'output file /var/log/caddy/access.log' || true)"
        log=\$(asroot journalctl -u caddy --since '-24h' --no-pager -o cat 2>&1 || true)
        printf '%s\\n' "\$log" | grep -m1 '^sudo:' || true
        # Failed tries to get or renew a certificate, and the successes: only failures after a name's last success count.
        tls=\$(printf '%s\\n' "\$log" | grep -E '("level":"error".*"logger":"tls\\.(obtain|renew|issuance)|certificate obtained successfully)' || true)
        for n in {$names}; do
          cat /etc/caddy/Caddyfile /etc/caddy/sites/*.caddy 2>/dev/null | grep -qE "^(http://)?\$n(:[0-9]+)? \{" && echo "site_\$n=yes" || echo "site_\$n=no"
          best=0
          for f in \$(asroot find {$home} -path '*/certificates/*' -name "\$n.crt" 2>/dev/null); do
            end=\$(asroot openssl x509 -enddate -noout -in "\$f" 2>/dev/null | cut -d= -f2)
            [ -n "\$end" ] && t=\$(date -d "\$end" +%s 2>/dev/null) && [ "\$t" -gt "\$best" ] && best=\$t
          done
          echo "expires_\$n=\$best"
          mine=\$(printf '%s\\n' "\$tls" | grep -F "\"identifier\":\"\$n\"" | awk '/certificate obtained successfully/ { buf = ""; next } { buf = buf \$0 "\\n" } END { printf "%s", buf }')
          echo "errors_\$n=\$(printf '%s' "\$mine" | grep -c . || true)"
          echo "last_error_\$n=\$(printf '%s' "\$mine" | tail -1 | sed -n 's/.*"error":"\\([^"]*\\)".*/\\1/p' | cut -c1-200)"
        done
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $hint = "Run: composer server setup --server={$server->name}";

        if (($p['installed'] ?? '') === 'no') {
            return Result::fail('Caddy is not installed')->withHint($hint);
        }
        if (($p['state'] ?? '') !== 'active') {
            return Result::fail('Caddy is not running ('.(($p['state'] ?? '') ?: 'unknown').')')
                ->withHint("Restart it: composer server fix --server={$server->name} --check=caddy\nWhy: composer server run --server={$server->name} -- sudo journalctl -u caddy -n 30")
                ->withRestart(['caddy' => 'restart']);
        }

        $results = [];
        if (($p['other'] ?? 'no') === 'active') {
            $results[] = Result::fail('nginx is running too, on a server whose type uses Caddy')->withHint($hint.' (it asks before replacing nginx)');
        }
        if (in_array($p['restart'] ?? '', ['', 'no'], true)) {
            $results[] = Result::warn("systemd won't restart Caddy if it stops")->withHint($hint);
        }

        $provider = Provision::dnsChallenge($server);
        if ($provider !== null && ! $output->needsSudo()) {
            $label = Provision::DNS_PROVIDERS[$provider]['name'];
            if ((int) ($p['dns_module'] ?? 0) === 0) {
                $results[] = Result::fail("Caddy has no {$label} plugin, so it can't get certificates through {$label}'s DNS")->withHint($hint);
            }
            if ((int) ($p['dns_token'] ?? 0) === 0) {
                $results[] = Result::fail("the {$label} token is missing on the server (".Provision::DNS_TOKEN_FILE.')')->withHint($hint);
            } elseif (($p['dns_mode'] ?? '640 root:caddy') !== '640 root:caddy') {
                $results[] = Result::warn(Provision::DNS_TOKEN_FILE." is {$p['dns_mode']}: only root and Caddy may read the {$label} token (640 root:caddy)")->withHint($hint);
            }
            $have = (string) ($p['caddy_version'] ?? '');
            $debian = (string) ($p['default_version'] ?? '');
            if ($have !== '' && $debian !== '' && version_compare($have, $debian, '<')) {
                $results[] = Result::warn("Caddy with the {$label} plugin is {$have}, but Debian's Caddy is {$debian}: it misses that update's fixes")->withHint($hint);
            }
        }

        $names = self::names($server);
        if ($names === []) {
            $results[] = Result::ok();

            return Result::worst($results, 'running (no domain yet)');
        }
        if ($output->needsSudo()) {
            $results[] = Result::skip("can't read the certificates without sudo");

            return Result::worst($results, 'running');
        }

        if (Provision::accessLogDays($server) !== null && ($p['access_log'] ?? '1') === '0' && ($p['site_'.$names[0]] ?? 'no') === 'yes') {
            $results[] = Result::warn('no access log, so there are no visitor numbers (composer server stats)')
                ->withHint("Run: composer server deploy --server={$server->name}");
        }

        $now = (int) ($p['now'] ?? time());
        $min = (int) ($server->setting('app.certificate_min_days') ?? 14);
        $texts = [];
        foreach ($names as $i => $name) {
            if (($p["site_{$name}"] ?? 'no') !== 'yes') {
                if ($i === 0) {
                    $results[] = Result::warn("the Caddyfile doesn't serve {$name}")
                        ->withHint("Run: composer server deploy --server={$server->name}");
                }

                continue;   // the www. counterpart is only there when its DNS was ready
            }
            $results[] = $result = self::certificate($name, $p, $now, $min, $provider);
            if ($result->status === Status::Ok) {
                $texts[] = $result->message;
            }
        }

        return Result::worst($results, 'running, '.implode(', ', $texts).(count($texts) === 1 ? ', renews itself' : ', renew themselves'));
    }

    /** One name's certificate: days left, and failed attempts to get or renew it. */
    private static function certificate(string $name, array $p, int $now, int $min, ?string $provider = null): Result
    {
        $expires = (int) ($p["expires_{$name}"] ?? 0);
        $errors = (int) ($p["errors_{$name}"] ?? 0);
        $lastError = $p["last_error_{$name}"] ?? '';
        $failing = $errors > 0
            ? " {$errors} failed attempt".($errors === 1 ? '' : 's').' to get or renew it in the last 24h'.($lastError !== '' ? ": {$lastError}" : '')
            : '';
        $why = $provider !== null
            ? "The certificate is made through ".Provision::DNS_PROVIDERS[$provider]['name']."'s DNS: its token must be valid and allowed to edit {$name}'s zone (see the dns-token check)\nWhy: composer server run -- sudo journalctl -u caddy -n 30"
            : "Let's Encrypt must reach this server on port 443 directly, and {$name} must point here.";

        if ($expires === 0) {
            return Result::warn("no certificate for {$name} yet.".$failing)->withHint($why);
        }

        $days = (int) floor(($expires - $now) / 86400);
        $text = "{$name}: {$days} days left";

        return match (true) {
            $days < 0 => Result::fail("{$name}: certificate expired.".$failing)->withHint($why),
            $days < $min => Result::fail($text.'.'.$failing)->withHint($why),
            $errors > 0 || $days < $min * 2 => Result::warn($text.'.'.$failing)->withHint($why),
            default => Result::ok($text),
        };
    }

    /** @return list<string> the domain, then its www. counterpart if it has one */
    private static function names(Server $server): array
    {
        $host = Provision::siteHost($server);
        if (! preg_match('/^[a-z0-9.-]+$/', $host)) {
            return [];
        }

        return array_values(array_filter([$host, Provision::alias($host)]));
    }
}
