<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * coturn, for servers with it in standards.services: running, listening on its
 * port over UDP and TCP, using a shared secret (no open relay), and refusing to
 * relay into private networks. Whether the app's TURN_SECRET matches can't be
 * seen from here.
 */
class Coturn extends Check
{
    public function name(): string { return 'coturn'; }

    public function category(): string { return 'web'; }

    public function applies(Server $server): bool
    {
        return Provision::hasCoturn($server);
    }

    public function command(Server $server): ?string
    {
        $port = (int) $server->setting('coturn.port', 3478);

        return <<<SH
        command -v turnserver >/dev/null || { echo "installed=no"; exit 0; }
        echo "state=\$(bus systemctl is-active coturn 2>/dev/null)"
        echo "udp=\$(ss -Hlnu "sport = :{$port}" 2>/dev/null | grep -c .)"
        echo "tcp=\$(ss -Hlnt "sport = :{$port}" 2>/dev/null | grep -c .)"
        conf=\$(asroot cat /etc/turnserver.conf 2>&1)
        printf '%s\\n' "\$conf" | grep -m1 '^sudo:' || true
        echo "secret=\$(printf '%s\\n' "\$conf" | grep -cE '^static-auth-secret=.{32,}')"
        echo "auth=\$(printf '%s\\n' "\$conf" | grep -cx 'use-auth-secret')"
        echo "denied=\$(printf '%s\\n' "\$conf" | grep -c '^denied-peer-ip=')"
        echo "tcprelay=\$(printf '%s\\n' "\$conf" | grep -cx 'no-tcp-relay')"
        echo "local=\$(asroot nft list table inet server_kit_coturn 2>/dev/null | grep -c 'fib daddr type local')"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $setup = "Run: composer server setup --server={$server->name}";
        $port = (int) $server->setting('coturn.port', 3478);

        if (($p['installed'] ?? '') === 'no') {
            return Result::fail('coturn is not installed')->withHint($setup);
        }
        if (($p['state'] ?? '') !== 'active') {
            return Result::fail('coturn is not running ('.(($p['state'] ?? '') ?: 'unknown').')')
                ->withHint("Why: composer server run --server={$server->name} -- sudo journalctl -u coturn -n 30");
        }

        $results = [];
        if ((int) ($p['udp'] ?? 0) === 0 || (int) ($p['tcp'] ?? 0) === 0) {
            $missing = implode(' and ', array_keys(array_filter(['UDP' => (int) ($p['udp'] ?? 0) === 0, 'TCP' => (int) ($p['tcp'] ?? 0) === 0])));
            $results[] = Result::fail("not listening on port {$port} over {$missing}")->withHint($setup);
        }
        if ($output->needsSudo()) {
            $results[] = Result::skip("can't read /etc/turnserver.conf without sudo");
        } else {
            if ((int) ($p['auth'] ?? 0) === 0 || (int) ($p['secret'] ?? 0) === 0) {
                $results[] = Result::fail('no shared secret: anyone could use the relay, or no one can')->withHint($setup);
            }
            if ((int) ($p['denied'] ?? 0) === 0) {
                $results[] = Result::fail('it may relay into private networks (no denied-peer-ip)')->withHint($setup);
            }
            if ((int) ($p['tcprelay'] ?? 0) === 0) {
                $results[] = Result::fail('it relays TCP to anywhere, so anyone can use the server as a proxy (no no-tcp-relay)')->withHint($setup);
            }
            if ((int) ($p['local'] ?? 0) === 0) {
                $results[] = Result::fail("it may relay to this server's own SSH and other services, past the firewall")->withHint($setup);
            }
        }

        return Result::worst($results, "running on {$port} (UDP and TCP), shared secret, no private networks or the server itself");
    }
}
