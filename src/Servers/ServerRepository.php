<?php

namespace PaulBonnette\ServerKit\Servers;

use InvalidArgumentException;

/**
 * Builds Server objects from the server-kit config and picks servers by name or tag.
 */
final class ServerRepository
{
    /** Older role names still accepted. */
    private const ROLE_ALIASES = ['pi' => 'python'];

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
     * Names in 'overrides' that are no server's name (a server renamed, or a
     * typo): their settings reach no server. Each with a suggestion.
     *
     * @return array<string, string> name => " Did you mean ...? Servers: ..."
     */
    public function strayOverrides(): array
    {
        $names = array_keys($this->config['servers'] ?? []);
        if ($names === []) {
            return [];
        }
        $stray = [];
        foreach (array_keys((array) ($this->config['overrides'] ?? [])) as $name) {
            $name = (string) $name;
            if (! in_array($name, $names, true)) {
                $stray[$name] = self::suggest($name, array_flip($names));
            }
        }

        return $stray;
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
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach (array_keys($all) as $name) {
            $distance = str_starts_with($name, strtolower($typed)) ? 0 : levenshtein(strtolower($typed), $name);
            if ($distance < $bestDistance && ($distance === 0 || $distance <= (strlen($name) >= 3 ? 2 : 1))) {
                [$best, $bestDistance] = [$name, $distance];
            }
        }

        return ($best !== null ? " Did you mean {$best}?" : '').' Servers: '.implode(', ', array_keys($all));
    }

    /** @param  array<string, mixed>  $entry */
    private function make(string $name, array $entry): Server
    {
        if (empty($entry['host'])) {
            throw new InvalidArgumentException("Server '{$name}' has no host.");
        }

        $role = (string) ($entry['role'] ?? 'laravel');
        $role = self::ROLE_ALIASES[$role] ?? $role;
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
            config: $this->resolveConfig($name, $role, $entry['ssh_from'] ?? null, [
                'database_password' => $entry['db_password'] ?? null,
            ]),
            branch: trim((string) ($entry['branch'] ?? '')) ?: 'main',
        );
    }

    /**
     * Base config, then role overrides, then server overrides. A server's own
     * ssh_from (SERVER_KIT_n_SSH_FROM) replaces the 'admin' firewall source, and
     * its database password (SERVER_KIT_n_DB_PASSWORD) sets app.database_password.
     *
     * @param  array<string, mixed>  $app  app.* values from the server's own settings
     */
    public function resolveConfig(string $name, string $role, mixed $sshFrom = null, array $app = []): array
    {
        $config = $this->config;
        unset($config['servers'], $config['role_overrides'], $config['overrides']);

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

        return self::coturnRules($config);
    }

    /**
     * coturn in standards.services opens its port (UDP and TCP) and relay range
     * (UDP) to everyone, unless rules for those ports are there already.
     */
    private static function coturnRules(array $config): array
    {
        if (! in_array('coturn', (array) ($config['standards']['services'] ?? []), true)) {
            return $config;
        }
        $have = array_map(fn (array $rule) => (string) $rule['port'], $config['firewall']['rules'] ?? []);
        $port = (string) ($config['coturn']['port'] ?? 3478);
        $relay = (string) ($config['coturn']['relay_ports'] ?? '49160:49260');

        foreach ([[$port, 'any', 'TURN'], [$relay, 'udp', 'TURN relay']] as [$p, $proto, $comment]) {
            if (! in_array($p, $have, true)) {
                $config['firewall']['rules'][] = ['port' => $p, 'proto' => $proto, 'from' => ['any'], 'comment' => $comment];
            }
        }

        return $config;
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
