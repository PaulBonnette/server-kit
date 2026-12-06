<?php

namespace PaulBonnette\ServerKit;

use Composer\InstalledVersions;

/**
 * The project's config/server-kit.php: a full copy of the package's config,
 * stamped with 'written' (its config-version, which server-kit, which day), so
 * server-kit can tell when the standard types, services and checks are newer.
 */
final class ConfigFile
{
    /**
     * The config-version of the standard types, services and checks. Raise it
     * whenever they change, and say what changed in CHANGES: a test fails until
     * FINGERPRINT matches them again.
     */
    public const VERSION = 6;

    /** @var array<int, string> config-version => what changed in it */
    public const CHANGES = [
        1 => 'types (laravel-website, pi-sensor) and the ports of each service',
        2 => "'servers' and firewall 'admin' guarded with class_exists(ServerList::class), so the file loads on a server without server-kit (composer install --no-dev)",
        3 => 'the login-alerts check (security.login_alerts: a message on your phone when certain users log in)',
        4 => 'coturn removed: no coturn service, settings or check (setup no longer installs it)',
        5 => "'os' removed from types: server-kit needs Ubuntu 26.04 or later, or Debian 13 or later, and stops on anything older (nothing to configure)",
        6 => 'three web checks for Laravel sites: exposed (private files like .env and .git are not served), sitemap (robots.txt and sitemap.xml for search engines) and not-found (the last day of 404s, and broken links on your own pages)',
    ];

    /**
     * Settings server-kit no longer has, by the config-version that removed
     * them: a project file that still has one should drop it.
     *
     * @var array<int, list<string>>  dot paths; 'service:x' = x in services, 'check:X' = check class X in a check list, 'type:k' = key k in any type
     */
    public const REMOVED = [
        4 => ['service:coturn', 'coturn', 'check:Coturn'],
        5 => ['type:os'],
    ];

    /**
     * What the project's file still has that server-kit removed, e.g.
     * "services.coturn (removed in config version 4)".
     *
     * @return list<string>
     */
    public static function leftovers(array $project): array
    {
        $found = [];
        foreach (self::REMOVED as $version => $paths) {
            foreach ($paths as $path) {
                $where = match (true) {
                    str_starts_with($path, 'service:') => isset($project['services'][substr($path, 8)]) ? 'services.'.substr($path, 8) : null,
                    str_starts_with($path, 'check:') => self::checkListsWith($project, substr($path, 6)),
                    str_starts_with($path, 'type:') => self::typesWith($project, substr($path, 5)),
                    default => array_key_exists($path, $project) ? "'{$path}' settings" : null,
                };
                if ($where !== null) {
                    $found[] = "{$where} (removed in config version {$version})";
                }
            }
        }

        return $found;
    }

    /** "'os' in types.laravel-website, types.pi-sensor", or null. */
    private static function typesWith(array $project, string $key): ?string
    {
        $types = [];
        foreach ((array) ($project['types'] ?? []) as $name => $def) {
            if (is_array($def) && array_key_exists($key, $def)) {
                $types[] = "types.{$name}";
            }
        }

        return $types === [] ? null : "'{$key}' in ".implode(', ', $types);
    }

    /** "Checks\Coturn::class in checks.laravel, checks.python", or null. */
    private static function checkListsWith(array $project, string $check): ?string
    {
        $lists = [];
        foreach ((array) ($project['checks'] ?? []) as $name => $classes) {
            foreach ((array) $classes as $class) {
                if (is_string($class) && class_basename($class) === $check) {
                    $lists[] = "checks.{$name}";
                }
            }
        }

        return $lists === [] ? null : "Checks\\{$check}::class in ".implode(', ', $lists);
    }

    /** The fingerprint of the standard types, services and checks at VERSION. */
    public const FINGERPRINT = '6b399048';

    /** The sections the version covers: what --compare shows. */
    public const STANDARD = ['types', 'services', 'checks'];

    public static function packagePath(): string
    {
        return dirname(__DIR__).'/config/server-kit.php';
    }

    /** "dev-main b0447a7", "v0.4.0", or "dev" when server-kit isn't installed with Composer. */
    public static function version(): string
    {
        if (! class_exists(InstalledVersions::class) || ! InstalledVersions::isInstalled('paulbonnette/server-kit')
            || InstalledVersions::getRootPackage()['name'] === 'paulbonnette/server-kit') {   // its own checkout
            return 'dev';
        }
        $pretty = (string) InstalledVersions::getPrettyVersion('paulbonnette/server-kit');
        $ref = substr((string) InstalledVersions::getReference('paulbonnette/server-kit'), 0, 7);

        return str_starts_with($pretty, 'dev-') && $ref !== '' ? "{$pretty} {$ref}" : $pretty;
    }

    /** @param  array<string, mixed>  $config */
    public static function fingerprint(array $config): string
    {
        $standard = [];
        foreach (self::STANDARD as $key) {
            $standard[$key] = $config[$key] ?? [];
        }

        return substr(sha1((string) json_encode($standard)), 0, 8);
    }

    /** @return array<string, mixed> the package's config as written (not merged) */
    public static function standard(): array
    {
        return require self::packagePath();
    }

    /** The package's config file, stamped for today. */
    public static function text(?string $date = null): string
    {
        return self::stamp((string) file_get_contents(self::packagePath()), $date);
    }

    /** $text with its 'written' stamp set (replaced, or added at the top of the array). */
    public static function stamp(string $text, ?string $date = null): string
    {
        $date ??= date('Y-m-d');
        $by = self::version();
        $v = self::VERSION;
        $block = "    // Config version {$v}, written by server-kit {$by} on {$date}. When server-kit has a\n"
            ."    // newer one, health says so; to see how yours differs: composer server config --compare\n"
            ."    'written' => ['config-version' => {$v}, 'by' => '{$by}', 'on' => '{$date}'],\n";

        $pattern = "/^    \\/\\/ (?:Written by server-kit|Config version).*\\n(?:    \\/\\/.*\\n)*    'written' => \\[.*\\],\\n/m";
        if (preg_match($pattern, $text)) {
            return (string) preg_replace_callback($pattern, fn () => $block, $text, 1);
        }

        return (string) preg_replace_callback('/^return \[\n/m', fn ($m) => $m[0]."\n".$block, $text, 1);
    }

    /** @return array{by?: string, on?: string, standard?: string}|null the project file's stamp, or null without one */
    public static function written(array $project): ?array
    {
        return isset($project['written']) && is_array($project['written']) ? $project['written'] : null;
    }

    /** The project file's config-version (0 when it doesn't say). */
    public static function versionOf(array $written): int
    {
        return (int) ($written['config-version'] ?? 0);
    }

    /**
     * When the project's file has an older config-version than this server-kit:
     * which versions, and the commands to see the changes and to update. When
     * it's current but still has settings server-kit removed: which. Null when
     * all is well or there's no file.
     */
    public static function notice(?array $project): ?string
    {
        if ($project === null) {
            return null;
        }
        $mine = self::versionOf(self::written($project) ?? []);
        if ($mine >= self::VERSION) {
            $leftovers = self::leftovers($project);

            return $leftovers === [] ? null : "config/server-kit.php still has settings server-kit removed: delete them.\n  - ".implode("\n  - ", $leftovers)
                ."\n  Or take the current file: composer server config --force   (yours is kept as config/server-kit.old.php)";
        }
        $on = self::written($project)['on'] ?? null;

        return "config/server-kit.php should be upgraded from version {$mine}".($on !== null ? " (published {$on})" : '').' to current version '.self::VERSION.".\n"
            ."  See the changes:  composer server config --compare\n"
            ."  Take version ".self::VERSION.":   composer server config --force           (yours is kept as config/server-kit.old.php)\n"
            ."  Keep yours:       composer server config --update-written  (after copying what you want from --compare)";
    }

    /**
     * How the project's types, services and checks differ from the standard
     * ones: changed, only in the standard (new), only in yours.
     *
     * @return list<string>
     */
    public static function compare(array $project): array
    {
        $standard = self::standard();
        $lines = [];
        foreach (self::STANDARD as $section) {
            $mine = (array) ($project[$section] ?? []);
            $theirs = (array) ($standard[$section] ?? []);
            foreach ($theirs as $name => $value) {
                if (! array_key_exists($name, $mine)) {
                    $lines[] = "+ {$section}.{$name}: new in the standard: ".self::show($value);
                } elseif ($mine[$name] != $value) {
                    foreach (self::changes("{$section}.{$name}", $mine[$name], $value) as $line) {
                        $lines[] = $line;
                    }
                }
            }
            foreach (array_diff_key($mine, $theirs) as $name => $value) {
                $lines[] = "  {$section}.{$name}: yours only";
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function changes(string $path, mixed $mine, mixed $theirs): array
    {
        if (is_array($mine) && is_array($theirs) && ! array_is_list($mine) && ! array_is_list($theirs)) {
            $lines = [];
            foreach (array_unique([...array_keys($theirs), ...array_keys($mine)]) as $key) {
                if (($mine[$key] ?? null) != ($theirs[$key] ?? null)) {
                    $lines = [...$lines, ...self::changes("{$path}.{$key}", $mine[$key] ?? null, $theirs[$key] ?? null)];
                }
            }

            return $lines;
        }
        if (is_array($mine) && is_array($theirs) && array_is_list($mine) && array_is_list($theirs)) {
            $added = array_values(array_diff(array_map('strval', $theirs), array_map('strval', $mine)));
            $removed = array_values(array_diff(array_map('strval', $mine), array_map('strval', $theirs)));
            $lines = [];
            if ($added !== []) {
                $lines[] = "~ {$path}: the standard also has ".implode(', ', array_map([self::class, 'short'], $added));
            }
            if ($removed !== []) {
                $lines[] = "~ {$path}: yours also has ".implode(', ', array_map([self::class, 'short'], $removed));
            }

            return $lines ?: ["~ {$path}: same items, another order"];
        }

        return ["~ {$path}: yours ".self::show($mine).', the standard '.self::show($theirs)];
    }

    private static function show(mixed $value): string
    {
        return match (true) {
            $value === null => '(none)',
            is_array($value) => (string) json_encode(array_is_list($value) ? array_map([self::class, 'short'], $value) : $value, JSON_UNESCAPED_SLASHES),
            is_bool($value) => $value ? 'true' : 'false',
            default => var_export($value, true),
        };
    }

    /** A check class by its short name. */
    private static function short(mixed $value): string
    {
        $value = (string) $value;

        return str_contains($value, '\\') ? substr($value, strrpos($value, '\\') + 1) : $value;
    }
}
