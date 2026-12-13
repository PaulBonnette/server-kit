<?php

namespace PaulBonnette\ServerKit\Composer;

/**
 * SERVER_KIT_PROJECTS=~/portfolio,~/shop in a folder's .env: `composer server` there also covers those
 * projects' servers. Nothing is copied: for their servers the same command runs in their own folder,
 * with their .env, config and code.
 */
final class Projects
{
    /** With no server named, these cover every project too: they only look. */
    private const ALL = ['list', 'health', 'info', 'access', 'audit'];

    /**
     * Where the command runs: [folder => the arguments after `server`], '.' being this folder.
     *
     * @param  list<string>  $rest  the sub-command and its arguments
     * @return array<string, list<string>>
     *
     * @throws \RuntimeException a listed project can't be used, or two have a server of the same name
     */
    public static function plan(string $here, array $rest): array
    {
        $projects = self::listed($here);
        if ($projects === []) {
            return ['.' => $rest];
        }

        $mine = self::aliases(self::env($here));
        $theirs = [];
        foreach ($projects as $written => $folder) {
            foreach (self::aliases(self::env($folder)) as $alias) {
                if (isset($theirs[$alias])) {
                    throw new \RuntimeException("{$theirs[$alias]} and {$written} both have a server called {$alias}. Change SERVER_KIT_n_ALIAS in one of their .env files.");
                }
                if (! in_array($alias, $mine, true)) {
                    $theirs[$alias] = $written;
                }
            }
        }

        // The servers named: bare words and --server values. Other words (a command to run, a branch) name none.
        $named = [];
        foreach (array_slice($rest, 1) as $i => $arg) {
            $value = str_starts_with($arg, '--server=') ? substr($arg, 9) : (str_starts_with($arg, '-') ? '' : $arg);
            foreach (explode(',', $value) as $name) {
                if (in_array($name, $mine, true) || isset($theirs[$name])) {
                    $named[$i + 1][$name] = $theirs[$name] ?? '.';
                }
            }
        }

        if ($named === []) {
            $every = in_array($rest[0] ?? '', self::ALL, true) && ! in_array('--json', $rest, true);

            return $every ? ['.' => $rest] + array_map(fn () => $rest, $projects) : ['.' => $rest];
        }

        $plan = [];
        foreach ($named as $names) {
            foreach ($names as $home) {
                $plan[$home] ??= [];
            }
        }
        foreach (array_keys($plan) as $home) {
            foreach ($rest as $i => $arg) {
                if (! isset($named[$i])) {
                    $plan[$home][] = $arg;

                    continue;
                }
                $keep = array_keys(array_filter($named[$i], fn ($at) => $at === $home));
                if ($keep !== []) {
                    $plan[$home][] = (str_starts_with($arg, '--server=') ? '--server=' : '').implode(',', $keep);
                }
            }
        }

        return $plan;
    }

    /**
     * The listed projects: [as written => folder].
     *
     * @return array<string, string>
     */
    public static function listed(string $here): array
    {
        if (! preg_match('/^SERVER_KIT_PROJECTS=([^#\r\n]*)/m', self::env($here), $m)) {
            return [];
        }
        $projects = [];
        foreach (array_filter(array_map(fn ($p) => trim($p, " \t\"'"), explode(',', $m[1]))) as $written) {
            $folder = str_starts_with($written, '~/') ? getenv('HOME').substr($written, 1) : $written;
            $folder = str_starts_with($folder, '/') ? $folder : "{$here}/{$folder}";
            if (! is_file("{$folder}/artisan")) {
                throw new \RuntimeException("SERVER_KIT_PROJECTS in .env lists {$written}, which isn't a Laravel project. Correct the path, or take it out.");
            }
            if (! is_dir("{$folder}/vendor/paulbonnette/server-kit")) {
                throw new \RuntimeException("{$written} doesn't have server-kit. Install it there (composer require --dev paulbonnette/server-kit:dev-main), or take it out of SERVER_KIT_PROJECTS.");
            }
            $projects[$written] = $folder;
        }

        return $projects;
    }

    private static function env(string $folder): string
    {
        return is_readable("{$folder}/.env") ? (string) file_get_contents("{$folder}/.env") : '';
    }

    /** @return list<string> */
    private static function aliases(string $env): array
    {
        preg_match_all('/^SERVER_KIT_\d+_(?:ALIAS|NAME)=[ \t]*["\']?([A-Za-z0-9._-]+)/m', $env, $m);

        return $m[1];
    }
}
