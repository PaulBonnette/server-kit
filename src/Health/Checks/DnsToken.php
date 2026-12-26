<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * The token a server gets its certificates with (SERVER_KIT_n_DNS_TOKEN): does the DNS provider still
 * accept it, and does it reach the zone of the site's domain? Asked from the server, with the token it
 * really has. A revoked or too-narrow token is found now, not when the renewal fails weeks later.
 */
class DnsToken extends Check
{
    public function name(): string
    {
        return 'dns-token';
    }

    public function category(): string
    {
        return 'web';
    }

    public function applies(Server $server): bool
    {
        return Provision::dnsChallenge($server) !== null && Provision::siteHost($server) !== '';
    }

    public function advice(Server $server): ?string
    {
        return "Make a new token in the DNS provider (Zone → Zone → Read, Zone → DNS → Edit for the domain's zone), then: composer server edit {$server->name} --dns-token=THE_TOKEN  (and deploy again)";
    }

    public function command(Server $server): ?string
    {
        // Only Cloudflare for now. The token goes to curl on its standard input, not on a command line anyone can list.
        return <<<'SH'
        t=$(asroot sed -n 's/^CLOUDFLARE_API_TOKEN=//p' /etc/caddy/dns.env 2>/dev/null | head -1)
        if [ -z "$t" ]; then echo "token=missing"; exit 0; fi
        out=$(printf 'header = "Authorization: Bearer %s"\n' "$t" | curl -sS -m 20 -K - 'https://api.cloudflare.com/client/v4/zones?per_page=50' 2>&1 || true)
        echo "success=$(printf '%s' "$out" | grep -c '"success":true' || true)"
        echo "zones=$(printf '%s' "$out" | grep -o '"name":"[^"]*"' | sed 's/"name":"//; s/"$//' | tr '\n' ',')"
        echo "error=$(printf '%s' "$out" | grep -o '"message":"[^"]*"' | head -1 | cut -c12- | tr -d '"')"
        echo "curl=$(printf '%s' "$out" | grep -m1 '^curl:' | cut -c1-120)"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip("can't read the token without sudo");
        }
        $p = $output->pairs();
        $host = Provision::siteHost($server);
        $label = Provision::DNS_PROVIDERS[Provision::dnsChallenge($server)]['name'];

        if (($p['token'] ?? '') === 'missing') {
            return Result::fail('no token in '.Provision::DNS_TOKEN_FILE)->withHint("Run: composer server deploy --server={$server->name}");
        }
        if (($p['curl'] ?? '') !== '') {
            return Result::warn("couldn't ask {$label}: ".$p['curl']);
        }
        if ((int) ($p['success'] ?? 0) === 0) {
            $why = ($p['error'] ?? '') !== '' ? ": {$p['error']}" : '';

            return Result::fail("{$label} doesn't accept the token{$why}");
        }
        $zones = array_values(array_filter(explode(',', (string) ($p['zones'] ?? ''))));
        foreach ($zones as $zone) {
            if ($host === $zone || str_ends_with($host, ".{$zone}")) {
                return Result::ok("{$label} token reaches {$zone}");
            }
        }

        return Result::fail("the {$label} token works, but has no zone for {$host}".($zones !== [] ? ' (it sees '.implode(', ', array_slice($zones, 0, 5)).')' : ''));
    }
}
