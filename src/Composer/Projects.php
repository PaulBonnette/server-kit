<?php

namespace PaulBonnette\ServerKit\Composer;

/**
 * SERVER_KIT_PROJECTS=~/portfolio,pi-sensor in a folder's .env: `composer server` there also covers those
 * projects' servers. A bare name is the folder beside this one. Nothing is copied: a project with server-kit
 * runs the command in its own folder (its .env, config and code); any other folder's command runs here with
 * its .env (see Console\HomeFolder).
 */
final class Projects
{
    /** These only look: they see every project's servers as one list (Console\\MergeProjects). */
    private const LOOK = ['list', 'health', 'info', 'access', 'audit'];

    /** The folder key of a run here with every project's servers. */
    public const MERGED = '*';

    /** These need no server to be named, even when this folder has none of its own. */
    private const NO_SERVER = ['add', 'config', 'selftest'];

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

        $sub = $rest[0] ?? '';
        $homes = array_unique(array_merge([], ...array_values(array_map('array_values', $named))));
        if (in_array($sub, self::LOOK, true) && count($homes) !== 1) {
            return [self::MERGED => $rest];
        }
        if ($named === []) {
            if ($mine === [] && $theirs !== [] && ! in_array($sub, self::NO_SERVER, true)) {
                throw new \RuntimeException('Say which server: composer server '.$sub.' NAME, where NAME is one of '.implode(', ', array_keys($theirs)).'.');
            }

            return ['.' => $rest];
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
            if (! str_starts_with($folder, '/')) {
                $folder = is_dir("{$here}/{$folder}") ? "{$here}/{$folder}" : dirname($here)."/{$folder}";
            }
            if (! is_dir($folder)) {
                throw new \RuntimeException("SERVER_KIT_PROJECTS in .env lists {$written}, and there is no such folder. Correct the name, or take it out.");
            }
            $projects[$written] = $folder;
        }

        return $projects;
    }

    /** Whether the folder can run server-kit's commands itself. */
    public static function runsItself(string $folder): bool
    {
        return is_file("{$folder}/artisan") && is_dir("{$folder}/vendor/paulbonnette/server-kit");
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
