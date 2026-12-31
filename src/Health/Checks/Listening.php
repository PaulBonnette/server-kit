<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * The programs that wait for connections from outside, next to the ports the firewall config opens. The firewall check
 * reads the rules; this one reads what is behind them: a program nobody meant to offer, or another one than expected on
 * an open port. What listens on the server itself only (127.0.0.1) isn't counted.
 */
class Listening extends Check
{
    /** Which programs belong on the web's ports (systemd holds a port for a program it starts on demand). */
    private const WEB = ['caddy', 'nginx'];

    public function name(): string
    {
        return 'listening';
    }

    public function category(): string
    {
        return 'security';
    }

    public function advice(Server $server): ?string
    {
        return "See: composer server run --server={$server->name} -- sudo ss -tulnp";
    }

    public function command(Server $server): ?string
    {
        // UDP ports from the range programs get for their own outgoing questions (DNS) come and go: not a service.
        return <<<'SH'
        command -v ss >/dev/null || { echo "none=ss"; exit 0; }
        from=$(cut -f1 /proc/sys/net/ipv4/ip_local_port_range 2>/dev/null)
        grep -qs 'Raspberry Pi' /proc/device-tree/model && echo "pi=yes"
        asroot ss -tulnpH 2>&1 | awk -v from="${from:-32768}" '
          /sudo:/ {print; next}
          {n = split($5, a, ":"); port = a[n]; address = substr($5, 1, length($5) - length(port) - 1)}
          address ~ /^(127\.|\[::1\]|\[::ffff:127\.)/ || address ~ /%lo$/ {next}
          $1 == "udp" && port + 0 >= from + 0 {next}
          {name = ""; pid = ""
           if (match($0, /\(\("[^"]+"/)) name = substr($0, RSTART + 3, RLENGTH - 4)
           if (match($0, /pid=[0-9]+/)) pid = substr($0, RSTART + 4, RLENGTH - 4)
           print "listen", $1, port, (pid == "" ? "-" : pid), name}' | sort -u | while read -r word proto port pid name; do
            [ "$word" = listen ] || { echo "$word $proto $port $pid $name"; continue; }
            unit=$(sed -n 's/.*\/\([^/]*\.service\)$/\1/p' "/proc/$pid/cgroup" 2>/dev/null | head -n 1)
            echo "listen $proto $port ${unit:--} $name"
          done
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }
        if (isset($output->pairs()['none'])) {
            return Result::skip('ss is not installed');
        }
        $pi = isset($output->pairs()['pi']);
        $policy = FirewallPolicy::fromConfig((array) $server->setting('firewall', []));
        $results = [];
        $open = [];
        $seen = [];
        foreach ($output->lines() as $line) {
            if (preg_match('/^listen (tcp|udp) (\d+) (\S+) ?(.*)$/', $line, $m) !== 1) {
                continue;
            }
            [, $proto, $port, $unit, $program] = $m;
            $port = (int) $port;
            if (isset($seen["{$proto} {$port} {$program}"]) || self::ofTheNetwork($proto, $port, $program, $pi)) {
                continue;
            }
            $seen["{$proto} {$port} {$program}"] = true;
            $shown = ($program === '' ? 'an unknown program' : $program)." ({$port}/{$proto})";
            $see = 'See what it is: composer server run --server='.$server->name.' -- '
                .($unit === '-' ? 'sudo ss -tulnp' : 'systemctl status '.escapeshellarg($unit));

            // Caddy also takes 443/udp (HTTP/3) and 80 (to redirect), whether the firewall opens them or not,
            // and for a site on another port the same number over udp.
            if (in_array($program, self::WEB, true) && (in_array($port, [80, 443], true) || $proto === 'udp' && self::inPolicy($policy, 'tcp', $port))) {
                $open[$program][] = "{$port}/{$proto}";
            } elseif ($program === 'docker-proxy' && ! self::inPolicy($policy, $proto, $port)) {
                $results[] = Result::fail("{$shown} is open to everyone: Docker goes around the firewall")
                    ->withHint("{$see}  (publish it as 127.0.0.1:{$port} instead)");
            } elseif (! self::inPolicy($policy, $proto, $port) && $port !== $server->port) {
                $results[] = Result::warn("{$shown} listens to others, only the firewall stops them")
                    ->withHint("{$see}  (stop it, or let it listen on 127.0.0.1)");
            } elseif (($expected = self::expected($server, $proto, $port)) !== [] && ! in_array($program, [...$expected, 'systemd', 'docker-proxy'], true)) {
                $results[] = Result::fail("{$shown} is not the program expected there: ".implode(' or ', $expected))->withHint($see);
            } else {
                $open[$program][] = "{$port}/{$proto}";
            }
        }
        if ($seen === []) {
            return Result::warn('could not read what listens', array_slice($output->lines(), 0, 3));
        }
        ksort($open);
        $programs = array_map(fn (string $program, array $ports) => "{$program} (".implode(', ', array_unique($ports)).')', array_keys($open), $open);

        return Result::worst($results, 'only '.implode(', ', $programs));
    }

    /** What the machine needs to have an address on its network: asking for one (DHCP), and a Pi's name.local. */
    private static function ofTheNetwork(string $proto, int $port, string $program, bool $pi): bool
    {
        return $proto === 'udp' && (in_array($port, [68, 546], true) || ($pi && $port === 5353 && $program === 'avahi-daemon'));
    }

    private static function inPolicy(FirewallPolicy $policy, string $proto, int $port): bool
    {
        foreach ($policy->rules as $rule) {
            [$from, $to] = array_pad(explode(':', $rule->port, 2), 2, null);
            if ($rule->proto === $proto && $port >= (int) $from && $port <= (int) ($to ?? $from)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the programs that belong on this port, [] when any may be there */
    private static function expected(Server $server, string $proto, int $port): array
    {
        return match (true) {
            $proto === 'tcp' && $port === $server->port => ['sshd'],
            $server->app === 'laravel' && in_array($port, [80, 443], true) => self::WEB,
            default => [],
        };
    }
}
