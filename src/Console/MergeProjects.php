<?php

namespace PaulBonnette\ServerKit\Console;

use Dotenv\Dotenv;
use PaulBonnette\ServerKit\Composer\Projects;
use PaulBonnette\ServerKit\Servers\ServerList;
use Symfony\Component\Process\Process;

/**
 * The servers of every project in SERVER_KIT_PROJECTS, as if their lines were in this folder's .env:
 * one list, one table, one health report. For the commands that only look; a command that changes a
 * server runs in that server's own project.
 */
final class MergeProjects
{
    /**
     * This folder's servers, then each project's. An entry keeps what its own .env says: its project's
     * SERVER_KIT_SSH_FROM, and its project's code when it names no SERVER_KIT_n_SOURCE.
     *
     * @param  array<string, array<string, string>>  $servers  this folder's
     * @return array<string, array<string, string>>
     */
    public static function into(array $servers, string $here): array
    {
        foreach (Projects::listed($here) as $folder) {
            $env = "{$folder}/.env";
            $values = Dotenv::parse(is_readable($env) ? (string) file_get_contents($env) : '');
            foreach (ServerList::fromEnv($values) as $alias => $entry) {
                if (isset($servers[$alias])) {
                    continue;
                }
                if (! isset($entry['ssh_from']) && ($values['SERVER_KIT_SSH_FROM'] ?? '') !== '') {
                    $entry['ssh_from'] = $values['SERVER_KIT_SSH_FROM'];
                }
                if (! isset($entry['source']) && ! isset($entry['repo']) && is_file("{$folder}/artisan")) {
                    $origin = new Process(['git', 'config', '--get', 'remote.origin.url'], $folder);
                    $origin->run();
                    $entry['source'] = trim($origin->getOutput()) ?: $folder;
                }
                $servers[$alias] = $entry;
            }
        }

        return $servers;
    }
}
