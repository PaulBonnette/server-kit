<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerList;

/** The work-in-progress notice, shown once per command, and servers in .env without a type. */
final class Warning
{
    public static function show(Command $command): void
    {
        if ($command->hasOption('json') && $command->option('json')) {
            return;
        }
        if (getenv('SERVER_KIT_HANDED_OVER') === false) {   // else another folder's server-kit just said it
            $command->line('<fg=yellow>server-kit is a work in progress. Do not rely on it for servers you care about yet.</>');
        }
        foreach (ServerList::oldNames() as $n => $name) {
            $command->line("<fg=yellow>.env: SERVER_KIT_{$n}_NAME={$name} is the old spelling: rename it SERVER_KIT_{$n}_ALIAS={$name} (server-kit does the next time it changes .env).</>");
        }
        foreach (ServerList::untyped() as $n => $alias) {
            $command->line("<fg=yellow>.env: {$alias} has no SERVER_KIT_{$n}_TYPE, so it's a laravel-caddy. Add SERVER_KIT_{$n}_TYPE=laravel-caddy (or another type: composer server config --all); server-kit adds it the next time it changes .env.</>");
        }
    }
}
