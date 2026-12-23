<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * nginx, seen from the server: running, restarted by systemd if it stops, its config passing `nginx -t`,
 * serving the domain, holding a certificate for it with enough days left, certbot's renewal timer running
 * and its token file private, and no failed renewals in the last day. The other web server isn't there.
 * Unlike `certificate` this works when the site can't be reached from your machine.
 */
class Nginx extends Check
{
    private const LIVE = '/etc/letsencrypt/live';

    public function name(): string { return 'nginx'; }

    public function category(): string { return 'web'; }

    public function applies(Server $server): bool
    {
        return in_array('nginx', (array) $server->setting('standards.services', []), true);
    }

    public function advice(Server $server): ?string
    {
        return "Why: composer server run --server={$server->name} -- sudo journalctl -u nginx -n 30";
    }

    public function command(Server $server): ?string
    {
        $host = Provision::siteHost($server);
        $host = preg_match('/^[a-z0-9.-]+$/', $host) ? $host : '';
        $provider = Provision::dnsChallenge($server);
        $credentials = $provider !== null ? Provision::certbotCredentials($provider) : '';
        $live = self::LIVE.'/'.$host.'/fullchain.pem';
        $site = $host !== '' ? <<<SH
        echo "site=\$(asroot grep -lE '^[[:space:]]*server_name[[:space:]]+{$host}[[:space:];]' /etc/nginx/conf.d/server-kit-*.conf 2>/dev/null | head -1 | grep -c . || true)"
        end=\$(asroot openssl x509 -enddate -noout -in {$live} 2>/dev/null | cut -d= -f2)
        if [ -n "\$end" ]; then echo "expires=\$(date -d "\$end" +%s 2>/dev/null)"; else echo "expires=0"; fi
        echo "timer=\$(bus systemctl is-active certbot.timer 2>/dev/null)"
        echo "cred_mode=\$(asroot stat -c '%a %U:%G' {$credentials} 2>/dev/null)"
        echo "renew_errors=\$(asroot journalctl -u certbot.service --since '-24h' --no-pager -o cat 2>/dev/null | grep -ciE 'failed|error|exception' || true)"
        echo "last_error=\$(asroot journalctl -u certbot.service --since '-24h' --no-pager -o cat 2>/dev/null | grep -iE 'failed|error|exception' | tail -1 | cut -c1-200)"
        SH : '';

        return <<<SH
        command -v nginx >/dev/null || { echo "installed=no"; exit 0; }
        echo "state=\$(bus systemctl is-active nginx 2>/dev/null)"
        echo "restart=\$(bus systemctl show -p Restart --value nginx 2>/dev/null)"
        echo "now=\$(date +%s)"
        if out=\$(asroot nginx -t 2>&1); then echo "test=ok"; else echo "test=\$(printf '%s' "\$out" | grep -E 'emerg|error' | head -1 | cut -c1-200)"; fi
        command -v caddy >/dev/null && echo "other=\$(bus systemctl is-active caddy 2>/dev/null)" || echo "other=no"
        {$site}
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $hint = "Run: composer server setup --server={$server->name}";

        if (($p['installed'] ?? '') === 'no') {
            return Result::fail('nginx is not installed')->withHint($hint);
        }
        if (($p['state'] ?? '') !== 'active') {
            return Result::fail('nginx is not running ('.(($p['state'] ?? '') ?: 'unknown').')')
                ->withHint("Restart it: composer server fix --server={$server->name} --check=nginx\nWhy: composer server run --server={$server->name} -- sudo journalctl -u nginx -n 30")
                ->withRestart(['nginx' => 'restart']);
        }

        $results = [];
        if (in_array($p['restart'] ?? '', ['', 'no'], true)) {
            $results[] = Result::warn("systemd won't restart nginx if it stops")->withHint($hint);
        }
        if (($p['other'] ?? 'no') === 'active') {
            $results[] = Result::fail('Caddy is running too, on a server whose type uses nginx')->withHint($hint.' (it asks before replacing Caddy)');
        }
        if (isset($p['test']) && $p['test'] !== 'ok' && ! $output->needsSudo()) {
            $results[] = Result::fail("nginx's config doesn't pass its test: {$p['test']}")->withHint($hint);
        }

        $host = Provision::siteHost($server);
        if ($host === '' || ! array_key_exists('site', $p)) {
            return Result::worst($results, 'running'.($host === '' ? ' (no domain yet)' : ''));
        }
        if ($output->needsSudo()) {
            $results[] = Result::skip("can't read the certificate without sudo");

            return Result::worst($results, 'running');
        }

        if ((int) $p['site'] === 0) {
            $results[] = Result::warn("nginx doesn't serve {$host}")->withHint("Run: composer server deploy --server={$server->name}");
        }

        $provider = Provision::dnsChallenge($server);
        $label = $provider !== null ? Provision::DNS_PROVIDERS[$provider]['name'] : 'the DNS provider';
        $why = "The certificate is made through {$label}'s DNS: its token must be valid and allowed to edit {$host}'s zone (see the dns-token check). Why: composer server run --server={$server->name} -- sudo journalctl -u certbot.service -n 30";
        $now = (int) ($p['now'] ?? time());
        $min = (int) ($server->setting('app.certificate_min_days') ?? 14);
        $expires = (int) ($p['expires'] ?? 0);
        $errors = (int) ($p['renew_errors'] ?? 0);
        $failing = $errors > 0 ? " certbot reported {$errors} problem line".($errors === 1 ? '' : 's').' in the last 24h'.(($p['last_error'] ?? '') !== '' ? ": {$p['last_error']}" : '') : '';

        $text = null;
        if ($expires === 0) {
            $results[] = Result::fail("no certificate for {$host} yet.".$failing)->withHint($why);
        } else {
            $days = (int) floor(($expires - $now) / 86400);
            $text = "{$host}: {$days} days left";
            $results[] = match (true) {
                $days < 0 => Result::fail("{$host}: certificate expired.".$failing)->withHint($why),
                $days < $min => Result::fail($text.'.'.$failing)->withHint($why),
                $errors > 0 || $days < $min * 2 => Result::warn($text.'.'.$failing)->withHint($why),
                default => Result::ok($text),
            };
        }
        if (($p['timer'] ?? '') !== 'active') {
            $results[] = Result::fail("certbot's renewal timer isn't running (".(($p['timer'] ?? '') ?: 'unknown')."), so {$host}'s certificate won't renew")
                ->withHint("{$hint}\nWhy: composer server run --server={$server->name} -- sudo systemctl status certbot.timer");
        }
        if (($p['cred_mode'] ?? '600 root:root') !== '600 root:root') {
            $results[] = Result::warn("the {$label} token file is {$p['cred_mode']}: only root may read it (600 root:root)")->withHint($hint);
        }

        return Result::worst($results, 'running'.($text !== null ? ", {$text}, certbot renews it" : ''));
    }
}
