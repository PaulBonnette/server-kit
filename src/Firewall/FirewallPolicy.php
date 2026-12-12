<?php

namespace PaulBonnette\ServerKit\Firewall;

use InvalidArgumentException;

/**
 * The firewall rules a server should have, from the 'firewall' config.
 */
final class FirewallPolicy
{
    /** @param  list<UfwRule>  $rules */
    public function __construct(
        public readonly array $rules,
        public readonly string $defaultIncoming = 'deny',
        public readonly bool $strict = true,
    ) {}

    /** @param  array<string, mixed>  $config  the 'firewall' config section */
    public static function fromConfig(array $config): self
    {
        $sources = $config['sources'] ?? [];
        $rules = [];

        foreach ($config['rules'] ?? [] as $i => $rule) {
            $i = isset($rule['comment']) && $rule['comment'] !== '' ? "services.{$rule['comment']}" : "firewall rule {$i}";
            if (! isset($rule['port'])) {
                throw new InvalidArgumentException("{$i} has no port.");
            }
            $port = (string) $rule['port'];
            if (! preg_match('/^\d+(:\d+)?$/', $port)) {
                throw new InvalidArgumentException("{$i}: port '{$port}' must be a number or 'from:to'.");
            }

            $protos = match (strtolower((string) ($rule['proto'] ?? 'tcp'))) {
                'tcp' => ['tcp'],
                'udp' => ['udp'],
                'any', 'both' => ['tcp', 'udp'],
                default => throw new InvalidArgumentException("{$i}: proto must be tcp, udp or any (or none, for both)."),
            };

            foreach ((array) ($rule['from'] ?? []) as $from) {
                foreach (self::resolveSource((string) $from, $sources, $i) as $cidr) {
                    foreach ($protos as $proto) {
                        $r = new UfwRule($port, $proto, $cidr, (string) ($rule['comment'] ?? ''));
                        $rules[$r->key()] = $r;
                    }
                }
            }
        }

        return new self(
            array_values($rules),
            strtolower((string) ($config['default_incoming'] ?? 'deny')),
            (bool) ($config['strict'] ?? true),
        );
    }

    /** @return list<string> */
    private static function resolveSource(string $from, array $sources, int|string $i): array
    {
        if (array_key_exists($from, $sources)) {
            $list = array_map(fn ($s) => UfwStatus::normaliseSource((string) $s), (array) $sources[$from]);

            foreach ($list as $address) {
                if ($address !== 'any' && ! self::validAddress($address)) {
                    throw new InvalidArgumentException("firewall.sources.{$from}: '{$address}' is not a valid IP address or CIDR range.");
                }
            }

            return array_values(array_unique($list));
        }

        $normalised = UfwStatus::normaliseSource($from);
        if ($normalised === 'any' || self::validAddress($normalised)) {
            return [$normalised];
        }

        throw new InvalidArgumentException("{$i}: '{$from}' is not a source name, IP address or CIDR range.");
    }

    public static function validAddress(string $address): bool
    {
        [$ip, $bits] = array_pad(explode('/', $address, 2), 2, null);

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $max = 32;
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $max = 128;
        } else {
            return false;
        }

        return $bits === null || (ctype_digit($bits) && (int) $bits <= $max);
    }

    /** The home or office network of a private IPv4 address (192.168.1.104 → 192.168.1.0/24), or null for any other address. */
    public static function localNetwork(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) !== false) {
            return null;
        }
        $parts = explode('.', $ip);

        return "{$parts[0]}.{$parts[1]}.{$parts[2]}.0/24";
    }

    /** Whether a connection from $ip to $port/$proto would be let in. */
    public function allows(string $ip, int $port, string $proto = 'tcp'): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule->proto !== $proto) {
                continue;
            }
            [$from, $to] = array_pad(explode(':', $rule->port, 2), 2, null);
            if ($port < (int) $from || $port > (int) ($to ?? $from)) {
                continue;
            }
            if ($rule->source === 'any' || self::inRange($ip, $rule->source)) {
                return true;
            }
        }

        return false;
    }

    /** Whether any rule lets anyone reach this TCP port (false = no one can SSH in). */
    public function allowsSsh(int $port): bool
    {
        return $this->sshSources($port) !== [];
    }

    /**
     * The sources the rules let reach this TCP port.
     *
     * @return list<string>
     */
    public function sshSources(int $port): array
    {
        $sources = [];
        foreach ($this->rules as $rule) {
            [$from, $to] = array_pad(explode(':', $rule->port, 2), 2, null);
            if ($rule->proto === 'tcp' && $port >= (int) $from && $port <= (int) ($to ?? $from)) {
                $sources[] = $rule->source;
            }
        }

        return array_values(array_unique($sources));
    }

    /** Is $ip inside $range (an address or CIDR)? Works for IPv4 and IPv6. */
    public static function inRange(string $ip, string $range): bool
    {
        [$net, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $a = @inet_pton($ip);
        $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits === null ? strlen($a) * 8 : (int) $bits;

        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }

    /**
     * Compare with what the server has.
     *
     * @return array{missing: list<UfwRule>, unexpected: list<UfwRule>, matched: list<UfwRule>}
     */
    public function compare(UfwStatus $status): array
    {
        $expected = [];
        foreach ($this->rules as $rule) {
            $expected[$rule->key()] = $rule;
        }
        $actual = [];
        foreach ($status->rules as $rule) {
            $actual[$rule->key()] = $rule;
        }

        return [
            'missing' => array_values(array_diff_key($expected, $actual)),
            'unexpected' => array_values(array_diff_key($actual, $expected)),
            'matched' => array_values(array_intersect_key($expected, $actual)),
        ];
    }
}
