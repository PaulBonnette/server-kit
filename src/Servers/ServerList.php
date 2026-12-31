<?php

namespace PaulBonnette\ServerKit\Servers;

/**
 * Reads server definitions from SERVER_KIT_{n}_* environment variables
 * (e.g. SERVER_KIT_1_HOST).
 */
final class ServerList
{
    /** Settings that aren't one server's: SERVER_KIT_SSH_FROM. */
    public const SHARED = ['SSH_FROM', 'SSH', 'NTFY_TOPIC', 'NTFY_URL', 'PROJECTS', 'RESTORE_TEST_DAYS', 'CONTACT_TEST_DAYS', 'TESTING'];

    /** Still read, to say what replaced them. */
    public const OLD = ['NAME', 'PATH', 'REPO'];

    /** Gone, and what to do about a line that is still there; {n} is the server's number. */
    public const REMOVED = ['ROLE' => 'was removed: SERVER_KIT_{n}_TYPE says what the server is. Delete this line.'];

    /** NAME: the old spelling of ALIAS, still read so a server keeps its name (and production stays production). */
    public const KEYS = ['ALIAS', 'NAME', 'HOST', 'USER', 'PORT', 'PATH', 'URL', 'TYPE', 'TAGS', 'IDENTITY', 'SSH_FROM', 'BRANCH', 'DB_PASSWORD', 'DATABASE', 'QUEUE_WORKERS', 'QUEUES', 'REDIS', 'REDIS_FOR', 'SOURCE', 'REPO', 'RUN_EVERY', 'COMMAND', 'SITE_PACKAGES', 'APT_INSTALL', 'INTERFACES', 'BACKUP_TO', 'PROVIDER', 'DNS', 'DNS_TOKEN', 'SOFTWARE', 'IBMI_HOST', 'BASIC_AUTH', 'SECURITY_CONTACT'];

    /**
     * @param  array<string, mixed>|null  $env  defaults to $_ENV + $_SERVER + getenv()
     * @return array<string, array<string, mixed>> keyed by server name
     */
    public static function fromEnv(?array $env = null): array
    {
        $env ??= $_ENV + $_SERVER + (getenv() ?: []);

        $found = $forAll = [];
        foreach ($env as $key => $value) {
            // SERVER_KIT_n_EXCUSE_LOGIN_ALERTS (and _AS, _SINCE, _UNTIL): why the check login-alerts may fail; ALL for n:
            // on every server here. Kept when empty: health says the reason is missing.
            if (is_string($key) && is_scalar($value) && preg_match('/^(SERVER_KIT_(\d+|ALL)_EXCUSE_([A-Z0-9_]+?))(?:_(AS|SINCE|UNTIL))?$/', $key, $m)) {
                $excuse = [strtolower($m[4] ?? 'reason') => trim((string) $value), 'key' => $m[1]];
                $check = strtolower(str_replace('_', '-', $m[3]));
                if ($m[2] === 'ALL') {
                    $forAll[$check] = $excuse + ($forAll[$check] ?? []) + ['all' => '1'];
                } else {
                    $found[(int) $m[2]]['excuses'][$check] = $excuse + ($found[(int) $m[2]]['excuses'][$check] ?? []);
                }

                continue;
            }
            if (! is_string($key) || ! preg_match('/^SERVER_KIT_(\d+)_([A-Z_]+)$/', $key, $m)) {
                continue;
            }
            if (! in_array($m[2], self::KEYS, true) || ! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $field = strtolower($m[2]) === 'path' ? 'env_path' : strtolower($m[2]);   // refused later, with the reason
            $found[(int) $m[1]][$field] = trim((string) $value, " \t\"'");
        }

        ksort($found);

        $servers = [];
        foreach ($found as $n => $entry) {
            if (empty($entry['host'])) {
                continue;
            }
            $name = $entry['alias'] ?? $entry['name'] ?? "server{$n}";
            unset($entry['alias'], $entry['name']);
            $excuses = ($entry['excuses'] ?? []) + $forAll;   // its own first
            $entry = ($excuses === [] ? [] : ['excuses' => $excuses]) + $entry;
            $servers[$name] = $entry;
        }

        return $servers;
    }

    /** @return array<int, string> n => alias, for each server without SERVER_KIT_n_TYPE */
    public static function untyped(?array $env = null): array
    {
        $env ??= $_ENV + $_SERVER + (getenv() ?: []);
        $untyped = [];
        foreach ($env as $key => $value) {
            if (is_string($key) && preg_match('/^SERVER_KIT_(\d+)_HOST$/', $key, $m) && trim((string) $value) !== ''
                && ! isset($env["SERVER_KIT_{$m[1]}_TYPE"])) {
                $untyped[(int) $m[1]] = (string) ($env["SERVER_KIT_{$m[1]}_ALIAS"] ?? $env["SERVER_KIT_{$m[1]}_NAME"] ?? "server{$m[1]}");
            }
        }
        ksort($untyped);

        return $untyped;
    }

    /** @return array<int, string> n => name, for each server named with the old SERVER_KIT_n_NAME and no ALIAS */
    public static function oldNames(?array $env = null): array
    {
        $env ??= $_ENV + $_SERVER + (getenv() ?: []);
        $old = [];
        foreach ($env as $key => $value) {
            if (is_string($key) && preg_match('/^SERVER_KIT_(\d+)_NAME$/', $key, $m) && is_scalar($value) && trim((string) $value) !== ''
                && ! isset($env["SERVER_KIT_{$m[1]}_ALIAS"])) {
                $old[(int) $m[1]] = trim((string) $value, " \t\"'");
            }
        }
        ksort($old);

        return $old;
    }

    /**
     * A list of addresses from "203.0.113.7, 10.0.0.0/8" (or an array of them). An address may
     * carry a label to help you remember it: "home=203.0.113.7, lan=192.168.1.0/24".
     *
     * @return list<string>
     */
    public static function addresses(mixed $value): array
    {
        return array_values(array_unique(array_map(
            fn (string $entry) => preg_replace('/^[^=\s]+=/', '', $entry),
            self::entries($value),
        )));
    }

    /**
     * The same list as written, labels included.
     *
     * @return list<string>
     */
    public static function entries(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        return array_values(array_filter(
            array_map(fn ($a) => trim((string) $a, " \t\"'"), (array) $value),
            fn (string $a) => $a !== '',
        ));
    }
}
