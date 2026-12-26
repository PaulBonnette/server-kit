<?php

namespace PaulBonnette\ServerKit\Console;

use Dotenv\Dotenv;
use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\ServerList;
use Symfony\Component\Process\Process;

/**
 * SERVER_KIT_PROJECTS=~/portfolio,pi-sensor in a folder's .env: the SERVER_KIT_ lines of those folders'
 * .env files count as if they were in this one, so each setting is written in one place. A bare name is the
 * folder beside this one. Every command runs here; a server remembers its folder ('home'), where changes to
 * it are written and where its code is.
 */
final class MergeProjects
{
    /**
     * This folder's servers, then each listed folder's.
     *
     * @param  array<string, array<string, string>>  $servers  this folder's
     * @return array<string, array<string, string>>
     */
    public static function into(array $servers, string $here): array
    {
        $from = [];
        foreach (self::listed($here) as $written => $folder) {
            $env = "{$folder}/.env";
            $content = is_readable($env) ? (string) file_get_contents($env) : '';
            if (($problem = EnvFile::keyProblems($content, self::addsChecks($folder) ? null : EnvFile::checkNames(...), "{$written}/.env")) !== null) {
                throw new InvalidArgumentException($problem);
            }
            foreach (self::entries($folder, $content) as $alias => $entry) {
                if (isset($from[$alias])) {
                    throw new InvalidArgumentException("{$from[$alias]} and {$written} both have a server called {$alias}. Change SERVER_KIT_n_ALIAS in one of their .env files.");
                }
                if (! isset($servers[$alias])) {
                    $from[$alias] = $written;
                    $servers[$alias] = $entry;
                }
            }
        }

        return $servers;
    }

    /** Whether that project has health checks of its own ('checks' => ['add' => ...]), whose names aren't known here. */
    private static function addsChecks(string $folder): bool
    {
        $config = "{$folder}/config/server-kit.php";

        return is_readable($config) && str_contains((string) preg_replace('~^\s*(//|\*|\|).*$~m', '', (string) file_get_contents($config)), "'add'");
    }

    /**
     * The servers of one folder's .env text. An entry keeps what that file says: its SERVER_KIT_SSH_FROM for
     * every server, and its own code when the entry names no SERVER_KIT_n_SOURCE.
     *
     * @return array<string, array<string, string>>
     */
    public static function entries(string $folder, string $content): array
    {
        $values = Dotenv::parse($content);
        $entries = ServerList::fromEnv($values);
        foreach ($entries as $alias => $entry) {
            if (! isset($entry['ssh_from']) && ($values['SERVER_KIT_SSH_FROM'] ?? '') !== '') {
                $entry['ssh_from'] = $values['SERVER_KIT_SSH_FROM'];
            }
            if (! isset($entry['source']) && ! isset($entry['repo'])) {
                $origin = new Process(['git', 'config', '--get', 'remote.origin.url'], $folder);
                $origin->run();
                $entry['source'] = trim($origin->getOutput()) ?: $folder;
            }
            $entries[$alias] = $entry + ['home' => $folder];
        }

        return $entries;
    }

    /**
     * The listed folders: [as written => path].
     *
     * @return array<string, string>
     */
    public static function listed(string $here): array
    {
        $env = is_readable("{$here}/.env") ? (string) file_get_contents("{$here}/.env") : '';
        if (! preg_match('/^SERVER_KIT_PROJECTS=([^#\r\n]*)/m', $env, $m)) {
            return [];
        }
        $folders = [];
        foreach (array_filter(array_map(fn ($p) => trim($p, " \t\"'"), explode(',', $m[1]))) as $written) {
            $folder = str_starts_with($written, '~/') ? getenv('HOME').substr($written, 1) : $written;
            if (! str_starts_with($folder, '/')) {
                $folder = is_dir("{$here}/{$folder}") ? "{$here}/{$folder}" : dirname($here)."/{$folder}";
            }
            if (! is_dir($folder)) {
                throw new InvalidArgumentException("SERVER_KIT_PROJECTS in .env lists {$written}, and there is no such folder. Correct the name, or take it out.");
            }
            $folders[$written] = $folder;
        }

        return $folders;
    }
}
