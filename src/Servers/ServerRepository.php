<?php

namespace PaulBonnette\ServerKit\Servers;

use InvalidArgumentException;

/**
 * Builds Server objects from the server-kit config and picks servers by name or tag.
 */
final class ServerRepository
{
    /** The type for a server that still has SERVER_KIT_n_ROLE (or none). */
    public const ROLE_TYPES = ['laravel' => 'laravel-website', 'python' => 'pi-sensor', 'pi' => 'pi-sensor'];

    /** @param  array<string, mixed>  $config  the whole server-kit config */
    public function __construct(private readonly array $config) {}

    /** @return array<string, Server> keyed by name */
    public function all(): array
    {
        $servers = [];
        foreach ($this->config['servers'] ?? [] as $name => $entry) {
            $servers[$name] = $this->make((string) $name, (array) $entry);
        }

        return $servers;
    }

    /**
     * Select servers. Each selector is a server name, a tag, or 'all'.
     * No selectors = all servers.
     *
     * @param  list<string>  $selectors
     * @param  list<string>  $tags  servers must have every one of these tags
     * @return array<string, Server>
     */
    public function select(array $selectors = [], array $tags = []): array
    {
        $all = $this->all();

        if ($selectors === [] || in_array('all', $selectors, true)) {
            $picked = $all;
        } else {
            $picked = [];
            foreach ($selectors as $selector) {
                $matches = isset($all[$selector])
                    ? [$selector => $all[$selector]]
                    : array_filter($all, fn (Server $s) => $s->hasTag($selector));

                if ($matches === []) {
                    throw new InvalidArgumentException("No server or tag named '{$selector}'.".self::suggest($selector, $all));
                }
                $picked += $matches;
            }
        }

        foreach ($tags as $tag) {
            $picked = array_filter($picked, fn (Server $s) => $s->hasTag($tag));
        }

        return $picked;
    }

    /**
     * Names in 'overrides' that are no server's alias (usually a server whose
     * SERVER_KIT_n_ALIAS was changed in .env): their settings reach no server.
     * Each with the server it most likely meant: a close name, or else (one
     * stray entry, one server without overrides) that server.
     *
     * @return array<string, array{keys: list<string>, likely: ?string}>
     */
    public function strayOverrides(): array
    {
        $names = array_map('strval', array_keys($this->config['servers'] ?? []));
        $overrides = (array) ($this->config['overrides'] ?? []);
        if ($names === []) {
            return [];
        }
        $without = array_values(array_diff($names, array_map('strval', array_keys($overrides))));
        $stray = [];
        foreach ($overrides as $name => $settings) {
            $name = (string) $name;
            if (! in_array($name, $names, true)) {
                $stray[$name] = ['keys' => array_map('strval', array_keys((array) $settings)), 'likely' => self::closest($name, $names)];
            }
        }
        if (count($stray) === 1 && count($without) === 1 && $stray[array_key_first($stray)]['likely'] === null) {
            $stray[array_key_first($stray)]['likely'] = $without[0];
        }

        return $stray;
    }

    /**
     * The warning for stray overrides: one line, then what to do (with the
     * likely new alias when there is one).
     *
     * @param  array<string, array{keys: list<string>, likely: ?string}>  $stray
     * @return list<string>
     */
    public function strayOverrideLines(array $stray): array
    {
        if ($stray === []) {
            return [];
        }
        $aliases = implode(', ', array_keys($this->config['servers'] ?? []));
        $guesses = [];
        foreach ($stray as $name => $s) {
            if ($s['likely'] !== null) {
                $guesses[] = "{$name} → {$s['likely']}?";
            }
        }

        return [
            'Warning: config/server-kit.php overrides '.implode(', ', array_keys($stray))
                .' '.(count($stray) === 1 ? 'does' : 'do')." not refer to any server in .env's SERVER_KIT_n_ALIAS ({$aliases}).",
            '  Rename each to a server\'s alias, or delete it.'.($guesses !== [] ? ' '.implode(' ', $guesses) : ''),
        ];
    }

    public function find(string $name): Server
    {
        $all = $this->all();

        return $all[$name] ?? throw new InvalidArgumentException("No server named '{$name}'.".self::suggest($name, $all));
    }

    /**
     * " Did you mean test? Servers: website, test" for a mistyped name: the
     * closest name that starts the same or is a typo or two away.
     *
     * @param  array<string, Server>  $all
     */
    private static function suggest(string $typed, array $all): string
    {
        if ($all === []) {
            return ' No servers yet: composer server add';
        }
        $best = self::closest($typed, array_map('strval', array_keys($all)));

        return ($best !== null ? " Did you mean {$best}?" : '').' Servers: '.implode(', ', array_keys($all));
    }

    /** @param  list<string>  $names  the name closest to $typed: a prefix, or a typo or two away */
    private static function closest(string $typed, array $names): ?string
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($names as $name) {
            $distance = str_starts_with($name, strtolower($typed)) ? 0 : levenshtein(strtolower($typed), $name);
            if ($distance < $bestDistance && ($distance === 0 || $distance <= (strlen($name) >= 3 ? 2 : 1))) {
                [$best, $bestDistance] = [$name, $distance];
            }
        }

        return $best;
    }

    /** @param  array<string, mixed>  $entry */
    private function make(string $name, array $entry): Server
    {
        if (empty($entry['host'])) {
            throw new InvalidArgumentException("Server '{$name}' has no host.");
        }

        $type = self::typeName($entry);
        $types = (array) ($this->config['types'] ?? []);
        if (! isset($types[$type]) || ! is_array($types[$type])) {
            throw new InvalidArgumentException("Server '{$name}' has type '{$type}', which isn't in 'types' in config/server-kit.php"
                .($types === [] ? ' (there are none: composer server config writes the standard ones).' : ' ('.implode(', ', array_keys($types)).').'));
        }
        $role = (string) ($types[$type]['app'] ?? 'none');
        $tags = $entry['tags'] ?? [];
        if (is_string($tags)) {
            $tags = array_values(array_filter(array_map('trim', explode(',', $tags))));
        }

        return new Server(
            name: $name,
            host: (string) $entry['host'],
            user: isset($entry['user']) ? (string) $entry['user'] : null,
            port: (int) ($entry['port'] ?? 22),
            path: isset($entry['path']) ? rtrim((string) $entry['path'], '/') : null,
            url: isset($entry['url']) ? rtrim((string) $entry['url'], '/') : null,
            role: $role,
            tags: $tags,
            identity: isset($entry['identity']) ? (string) $entry['identity'] : null,
            config: $this->resolveConfig($name, $type, $entry['ssh_from'] ?? null, [
                'database_password' => $entry['db_password'] ?? null,
            ]),
            branch: trim((string) ($entry['branch'] ?? '')) ?: 'main',
            type: $type,
        );
    }

    /** The server's type: SERVER_KIT_n_TYPE, or the one for its old ROLE. */
    public static function typeName(array $entry): string
    {
        $type = strtolower(trim((string) ($entry['type'] ?? '')));
        if ($type !== '') {
            return $type;
        }
        $role = strtolower(trim((string) ($entry['role'] ?? 'laravel')));

        return self::ROLE_TYPES[$role] ?? $role;
    }

    /**
     * The settings for one server: everything in the config, with its type's
     * services, systems, checks, user and jobs, then (rarely used) the server's
     * own overrides and the old role_overrides. A server's own ssh_from
     * (SERVER_KIT_n_SSH_FROM) replaces the 'admin' firewall source, and its
     * database password (SERVER_KIT_n_DB_PASSWORD) sets app.database_password.
     * The firewall rules are its services' ports.
     *
     * @param  array<string, mixed>  $app  app.* values from the server's own settings
     */
    public function resolveConfig(string $name, string $type, mixed $sshFrom = null, array $app = []): array
    {
        $config = $this->config;
        unset($config['servers'], $config['role_overrides'], $config['overrides'], $config['types']);

        $def = (array) ($this->config['types'][$type] ?? []);
        $role = (string) ($def['app'] ?? 'none');
        if (isset($def['services'])) {
            $config['standards']['services'] = array_values((array) $def['services']);
        }
        if (isset($def['os'])) {
            $config['standards']['os'] = self::systems((array) $def['os']);
        }
        if (isset($def['user'])) {
            $config['security']['user'] = (string) $def['user'];
        }
        if (isset($def['jobs'])) {
            $config['jobs'] = array_merge((array) ($config['jobs'] ?? []), (array) $def['jobs']);
        }
        $checks = $def['checks'] ?? $role;
        $config['health_checks'] = is_array($checks)
            ? array_values($checks)
            : (array) ($this->config['checks'][$checks] ?? $this->config['roles'][$checks] ?? []);

        foreach ([$this->config['role_overrides'][$role] ?? [], $this->config['overrides'][$name] ?? []] as $overrides) {
            foreach ($overrides as $key => $value) {
                $config = self::applyOverride($config, (string) $key, $value);
            }
        }

        if ($sshFrom !== null && ServerList::addresses($sshFrom) !== []) {
            $config['firewall']['sources']['admin'] = ServerList::addresses($sshFrom);
        }
        foreach ($app as $key => $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                $config['app'][$key] = trim((string) $value);
            }
        }

        return self::serviceRules($config);
    }

    /** ['ubuntu 26.04', ...] (or the older [['id' => ..., 'version' => ...]]) as id/version pairs. */
    private static function systems(array $list): array
    {
        $systems = [];
        foreach ($list as $os) {
            if (is_array($os)) {
                $systems[] = $os;
            } elseif (preg_match('/^\s*(\S+)\s+(\S+)\s*$/', (string) $os, $m)) {
                $systems[] = ['id' => strtolower($m[1]), 'version' => $m[2]];
            } else {
                throw new InvalidArgumentException("os '{$os}' in config/server-kit.php: use 'id version', like 'ubuntu 26.04'.");
            }
        }

        return $systems;
    }

    /**
     * The firewall rules: the ports of the server's services (from 'services'),
     * after any rules written out in firewall.rules, which win for their ports.
     * coturn's port and relay range come from its ports there.
     */
    private static function serviceRules(array $config): array
    {
        $have = array_map(fn (array $rule) => (string) ($rule['port'] ?? ''), $config['firewall']['rules'] ?? []);
        foreach ((array) ($config['standards']['services'] ?? []) as $service) {
            foreach (self::ports((array) ($config['services'][$service] ?? [])) as [$port, $proto, $from]) {
                if (! in_array($port, $have, true)) {
                    $config['firewall']['rules'][] = ['port' => $port, 'proto' => $proto, 'from' => $from, 'comment' => $service];
                    $have[] = $port;
                }
                if ($service === 'coturn') {
                    $config['coturn'][str_contains($port, ':') ? 'relay_ports' : 'port'] ??= str_contains($port, ':') ? $port : (int) $port;
                }
            }
        }
        $config['firewall']['rules'] ??= [];

        return $config;
    }

    /**
     * A service's ports: '443/tcp' => 'any', '3478' => ['admin', '10.0.0.0/8'].
     *
     * @return list<array{0: string, 1: string, 2: list<string>}> port, proto, sources
     */
    public static function ports(array $spec): array
    {
        $ports = [];
        foreach ($spec as $key => $from) {
            [$port, $proto] = array_pad(explode('/', (string) $key, 2), 2, 'any');
            $ports[] = [trim($port), strtolower(trim($proto)), array_values(array_map('strval', (array) $from))];
        }

        return $ports;
    }

    private static function applyOverride(array $config, string $key, mixed $value): array
    {
        if ($key === 'firewall.rules.add') {
            $config['firewall']['rules'] = array_merge($config['firewall']['rules'] ?? [], array_values((array) $value));

            return $config;
        }

        if ($key === 'firewall.rules.remove') {
            $remove = array_map('strval', (array) $value);
            $config['firewall']['rules'] = array_values(array_filter(
                $config['firewall']['rules'] ?? [],
                fn (array $rule) => ! in_array((string) $rule['port'], $remove, true),
            ));

            return $config;
        }

        data_set($config, $key, $value);

        return $config;
    }
}
