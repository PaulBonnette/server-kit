<?php

namespace PaulBonnette\ServerKit\Deploy;

/**
 * What every Laravel project must pass before it is pushed or deployed: PHPStan (likely bugs), Pint
 * (formatting) and its tests. Each is on unless server-kit's own config switches it off
 * (app.phpstan, app.pint, app.tests): a project's composer.json can't.
 */
final class Standards
{
    /** The lowest level a project's own phpstan.neon may ask for. */
    public const LEVEL = 5;

    public const PINT = 'vendor/bin/pint --test';

    public const PHPSTAN = 'vendor/bin/phpstan analyse --no-progress --memory-limit=1G';

    public const PHPSTAN_FILES = ['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'];

    public function __construct(
        public readonly bool $phpstan = true,
        public readonly bool $pint = true,
        public readonly bool $tests = true,
    ) {}

    /** @param  callable(string, mixed): mixed  $setting  a server's setting, or the config */
    public static function from(callable $setting): self
    {
        return new self((bool) $setting('app.phpstan', true), (bool) $setting('app.pint', true), (bool) $setting('app.tests', true));
    }

    public static function off(): self
    {
        return new self(false, false, false);
    }

    public function any(): bool
    {
        return $this->phpstan || $this->pint || $this->tests;
    }

    public static function configFile(string $dir): ?string
    {
        foreach (self::PHPSTAN_FILES as $file) {
            if (is_file("{$dir}/{$file}")) {
                return $file;
            }
        }

        return null;
    }

    /** What's wrong with the level the project's own PHPStan file asks for, or null. A level set in an included file isn't read. */
    public static function levelProblem(string $dir): ?string
    {
        $file = self::configFile($dir);
        if ($file === null || ! preg_match('/^\s*level:\s*["\']?(\d+)/m', (string) file_get_contents("{$dir}/{$file}"), $m) || (int) $m[1] >= self::LEVEL) {
            return null;
        }

        return "{$file} asks for PHPStan level {$m[1]}; server-kit requires at least ".self::LEVEL.".\n"
            ."Set 'level: ".self::LEVEL."' in {$file}, fix what 'vendor/bin/phpstan analyse' reports, then commit.";
    }

    /** The phpstan.neon written for a project that has none. */
    public static function starterConfig(string $dir): string
    {
        $paths = array_values(array_filter(['app', 'routes'], fn (string $path) => is_dir("{$dir}/{$path}")));

        return "# Written by server-kit: PHPStan must pass before this project is pushed or deployed. Commit this file.\n"
            ."includes:\n    - vendor/larastan/larastan/extension.neon\n\n"
            ."parameters:\n    paths:\n".implode('', array_map(fn (string $path) => "        - {$path}\n", $paths ?: ['app']))
            .'    level: '.self::LEVEL."\n";
    }
}
