<?php

namespace PaulBonnette\ServerKit;

use Illuminate\Support\Arr;

/**
 * The project's config/server-kit.php holds only what the project changes; the
 * standard (every setting) stays in the package's config/server-kit.php. So
 * new checks, types and fixes arrive with `composer update`, and the project's
 * file has no version to keep up. It only has to change when server-kit
 * renames or removes a setting the file uses: see RENAMED.
 */
final class ConfigFile
{
    /**
     * Settings server-kit renamed or removed, by dot path ('*' = any key at
     * that level), with what to do instead. Only these (and NEEDS_VALUE) make a
     * project's file need a change.
     *
     * @var array<string, string>
     */
    public const RENAMED = [
        'written' => 'config files have no version any more: delete it',
        'types.laravel-website' => 'renamed laravel-caddy',
        'types.pi-sensor' => 'renamed pi-python',
        'types.python-pi' => 'renamed pi-python',
        'types.*.checks' => "a type names its check list with 'check_list'",
        'types.*.os' => 'server-kit needs Ubuntu 26.04 or later, or Debian 13 or later: nothing to configure',
        'checks.laravel' => "the check lists stay in server-kit: add yours with 'checks' => ['add' => [...]]",
        'checks.python' => "the check lists stay in server-kit: add yours with 'checks' => ['add' => [...]]",
        'checks.skip' => 'removed, every check runs: when one may fail on a server, say why with composer server excuse',
        'security.fail2ban' => 'removed, '.self::ALWAYS.'fail2ban',
        'security.unattended_upgrades' => 'removed, '.self::ALWAYS.'auto-updates',
        'security.min_keys' => 'removed, two keys are always asked for: when one is all right on a server, say why with composer server excuse --check=access',
        'app.scheduler' => 'removed, setup always adds it and '.self::ALWAYS.'scheduler',
        'standards.composer' => 'removed, '.self::ALWAYS.'composer',
        'app.sitemap_package' => 'removed: when a site makes its own sitemap, say so with composer server excuse --check=sitemap-job',
        'services.coturn' => 'coturn was removed: setup no longer installs it',
    ];

    /** Settings that need a value: null or 0 once switched a check off. [path => the check and the standard used instead] */
    private const NEEDS_VALUE = [
        'app.http_path' => ['http', "'/up'"],
        'app.certificate_min_days' => ['certificate', '14'],
        'restore_test_days' => ['restore-test', '30'],
        'contact_test_days' => ['contact-test', '30'],
    ];

    private const ALWAYS = 'it is always checked: when it may fail on a server, say why with composer server excuse --check=';

    /** Old type names in .env (SERVER_KIT_n_TYPE), and their new ones. */
    public const RENAMED_TYPES = [
        'laravel-website' => 'laravel-caddy',
        'pi-sensor' => 'pi-python',
        'python-pi' => 'pi-python',
    ];

    /** The standard: every setting, in the package. */
    public static function packagePath(): string
    {
        return dirname(__DIR__).'/config/server-kit.php';
    }

    /** The short file `composer server config` writes into a project. */
    public static function stubPath(): string
    {
        return dirname(__DIR__).'/resources/stubs/server-kit.php';
    }

    /** @return array<string, mixed> the package's config as written (not merged) */
    public static function standard(): array
    {
        return require self::packagePath();
    }

    public static function text(): string
    {
        return (string) file_get_contents(self::stubPath());
    }

    /**
     * What the project's file still has that server-kit renamed or removed,
     * e.g. "types.laravel-website: renamed laravel-caddy".
     *
     * @return list<string>
     */
    public static function leftovers(array $project): array
    {
        $found = [];
        foreach (self::RENAMED as $path => $instead) {
            foreach (self::find($project, explode('.', $path)) as $where) {
                $found[] = "{$where}: {$instead}";
            }
        }
        foreach (self::NEEDS_VALUE as $path => [$check, $standard]) {
            $value = Arr::get($project, $path, $standard);
            if ($value === null || $value === '' || (is_numeric($value) && $value < 1)) {
                $found[] = "{$path}: can't switch the check off any more, so {$standard} is used: when it may fail on a server, say why with composer server excuse --check={$check}";
            }
        }

        return $found;
    }

    /** @return list<string> the dot paths in $data that match $segments ('*' = any key) */
    private static function find(array $data, array $segments, string $prefix = ''): array
    {
        $segment = array_shift($segments);
        $keys = $segment === '*' ? array_keys($data) : (array_key_exists($segment, $data) ? [$segment] : []);
        $found = [];
        foreach ($keys as $key) {
            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            if ($segments === []) {
                $found[] = $path;
            } elseif (is_array($data[$key])) {
                $found = [...$found, ...self::find($data[$key], $segments, $path)];
            }
        }

        return $found;
    }

    /** What health says when the project's file uses a renamed or removed setting; null when all is well. */
    public static function notice(?array $project): ?string
    {
        $leftovers = $project === null ? [] : self::leftovers($project);

        return $leftovers === [] ? null : "config/server-kit.php uses settings server-kit renamed or removed:\n  - ".implode("\n  - ", $leftovers);
    }

    /**
     * What the project's file changes from the standard: each setting it sets,
     * with the standard value next to it.
     *
     * @return list<string>
     */
    public static function compare(array $project): array
    {
        return self::changes('', $project, self::standard());
    }

    /** @return list<string> */
    private static function changes(string $path, mixed $mine, mixed $theirs): array
    {
        $keyed = fn ($v) => is_array($v) && ($v === [] || ! array_is_list($v));
        if (is_array($mine) && ($mine === [] ? $keyed($theirs) : ! array_is_list($mine)) && ($keyed($theirs) || $theirs === null)) {
            $theirs ??= [];
            $lines = [];
            foreach ($mine as $key => $value) {
                $at = $path === '' ? (string) $key : "{$path}.{$key}";
                $lines = [...$lines, ...(array_key_exists($key, $theirs)
                    ? self::changes($at, $value, $theirs[$key])
                    : ["+ {$at}: ".self::show($value).' (yours only)'])];
            }

            return $lines;
        }
        if ($mine == $theirs) {
            return ["= {$path}: ".self::show($mine).' (the same as the standard)'];
        }

        return ["~ {$path}: ".self::show($mine).', the standard '.self::show($theirs)];
    }

    private static function show(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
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
