<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;

/** The work-in-progress notice, shown once per command, old .env keys to rename, and overrides that reach no server. */
final class Warning
{
    public static function show(Command $command): void
    {
        if ($command->hasOption('json') && $command->option('json')) {
            return;
        }
        $command->line('<fg=yellow>server-kit is a work in progress. Do not rely on it for servers you care about yet.</>');
        foreach (ServerList::oldNames() as $n) {
            $command->line("<fg=yellow>.env: rename SERVER_KIT_{$n}_NAME to SERVER_KIT_{$n}_ALIAS (lowercase letters and digits, starting with a letter: it also names the database).</>");
        }
        foreach (ServerList::untyped() as $n => $alias) {
            $command->line("<fg=yellow>.env: {$alias} has no SERVER_KIT_{$n}_TYPE, so it's a laravel-website. Add SERVER_KIT_{$n}_TYPE=laravel-website (or another type from config/server-kit.php); server-kit adds it the next time it changes .env.</>");
        }
        foreach (ServerList::oldRoles() as $n => $type) {
            $command->line("<fg=yellow>.env: replace SERVER_KIT_{$n}_ROLE with SERVER_KIT_{$n}_TYPE={$type} (a type from config/server-kit.php).</>");
        }
        $repo = new ServerRepository((array) config('server-kit', []));
        foreach ($repo->strayOverrideLines($repo->strayOverrides()) as $line) {
            $command->line("<fg=yellow>{$line}</>");
        }
    }
}
