<?php

namespace PaulBonnette\ServerKit\Servers;

/**
 * Reads server definitions from SERVER_KIT_{n}_* environment variables
 * (e.g. SERVER_KIT_1_HOST).
 */
final class ServerList
{
    /** NAME is ALIAS's old name, still read. */
    private const KEYS = ['ALIAS', 'NAME', 'HOST', 'USER', 'PORT', 'PATH', 'URL', 'ROLE', 'TYPE', 'TAGS', 'IDENTITY', 'SSH_FROM', 'BRANCH', 'DB_PASSWORD'];

    /**
     * @param  array<string, mixed>|null  $env  defaults to $_ENV + $_SERVER + getenv()
     * @return array<string, array<string, mixed>> keyed by server name
     */
    public static function fromEnv(?array $env = null): array
    {
        $env ??= $_ENV + $_SERVER + (getenv() ?: []);

        $found = [];
        foreach ($env as $key => $value) {
            if (! is_string($key) || ! preg_match('/^SERVER_KIT_(\d+)_([A-Z_]+)$/', $key, $m)) {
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
            $name = $entry['alias'] ?? $entry['name'] ?? "server{$n}";
            unset($entry['alias'], $entry['name']);
            $servers[$name] = $entry;
        }

        return $servers;
    }

    /** @return array<int, string> n => alias, for each server with neither SERVER_KIT_n_TYPE nor _ROLE */
    public static function untyped(?array $env = null): array
    {
        $env ??= $_ENV + $_SERVER + (getenv() ?: []);
        $untyped = [];
        foreach ($env as $key => $value) {
            if (is_string($key) && preg_match('/^SERVER_KIT_(\d+)_HOST$/', $key, $m) && trim((string) $value) !== ''
                && ! isset($env["SERVER_KIT_{$m[1]}_TYPE"]) && ! isset($env["SERVER_KIT_{$m[1]}_ROLE"])) {
                $untyped[(int) $m[1]] = (string) ($env["SERVER_KIT_{$m[1]}_ALIAS"] ?? $env["SERVER_KIT_{$m[1]}_NAME"] ?? "server{$m[1]}");
            }
        }
        ksort($untyped);

        return $untyped;
    }

    /** @return array<int, string> n => the type to use, for each server still with SERVER_KIT_n_ROLE (not _TYPE) */
    public static function oldRoles(?array $env = null): array
    {
        $env ??= $_ENV + $_SERVER + (getenv() ?: []);
        $old = [];
        foreach ($env as $key => $value) {
            if (is_string($key) && preg_match('/^SERVER_KIT_(\d+)_ROLE$/', $key, $m) && ! isset($env["SERVER_KIT_{$m[1]}_TYPE"])) {
                $old[(int) $m[1]] = ServerRepository::typeName(['role' => (string) $value]);
            }
        }
        ksort($old);

        return $old;
    }

    /** @return list<int> the n of each server still named by SERVER_KIT_n_NAME (not _ALIAS) */
    public static function oldNames(?array $env = null): array
    {
        $env ??= $_ENV + $_SERVER + (getenv() ?: []);
        $old = [];
        foreach (array_keys($env) as $key) {
            if (is_string($key) && preg_match('/^SERVER_KIT_(\d+)_NAME$/', $key, $m) && ! isset($env["SERVER_KIT_{$m[1]}_ALIAS"])) {
                $old[] = (int) $m[1];
            }
        }
        sort($old);

        return array_values(array_unique($old));
    }

    /**
     * A list of addresses from "203.0.113.7, 10.0.0.0/8" (or an array of them).
     *
     * @return list<string>
     */
    public static function addresses(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        return array_values(array_unique(array_filter(
            array_map(fn ($a) => trim((string) $a, " \t\"'"), (array) $value),
            fn (string $a) => $a !== '',
        )));
    }
}
