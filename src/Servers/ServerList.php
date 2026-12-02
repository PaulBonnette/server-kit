<?php

namespace PaulBonnette\ServerKit\Servers;

/**
 * Reads server definitions from LSK_{n}_* environment variables.
 */
final class ServerList
{
    private const KEYS = ['NAME', 'HOST', 'USER', 'PORT', 'PATH', 'URL', 'ROLE', 'TAGS', 'IDENTITY'];

    /**
     * @param  array<string, mixed>|null  $env  defaults to $_ENV + $_SERVER + getenv()
     * @return array<string, array<string, mixed>> keyed by server name
     */
    public static function fromEnv(?array $env = null): array
    {
        $env ??= $_ENV + $_SERVER + (getenv() ?: []);

        $found = [];
        foreach ($env as $key => $value) {
            if (! is_string($key) || ! preg_match('/^LSK_(\d+)_([A-Z]+)$/', $key, $m)) {
                continue;
            }
            if (! in_array($m[2], self::KEYS, true) || ! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $found[(int) $m[1]][strtolower($m[2])] = trim((string) $value, " \t\"'");
        }

        ksort($found);

        $servers = [];
        foreach ($found as $n => $entry) {
            if (empty($entry['host'])) {
                continue;
            }
            $name = $entry['name'] ?? "server-{$n}";
            unset($entry['name']);
            $servers[$name] = $entry;
        }

        return $servers;
    }
}
