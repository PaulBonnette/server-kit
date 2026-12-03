<?php

namespace PaulBonnette\ServerKit\Servers;

/**
 * Reads server definitions from SERVER_KIT_{n}_* environment variables
 * (e.g. SERVER_KIT_1_HOST). The older LSK_{n}_* names still work; when both
 * name the same number, SERVER_KIT_ wins.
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
        foreach (['LSK', 'SERVER_KIT'] as $prefix) {   // later prefix wins
            foreach ($env as $key => $value) {
                if (! is_string($key) || ! preg_match('/^'.$prefix.'_(\d+)_([A-Z]+)$/', $key, $m)) {
                    continue;
                }
                if (! in_array($m[2], self::KEYS, true) || ! is_scalar($value) || trim((string) $value) === '') {
                    continue;
                }
                $found[(int) $m[1]][strtolower($m[2])] = trim((string) $value, " \t\"'");
            }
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
