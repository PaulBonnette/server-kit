<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerList;

/** The beta notice, shown once per command, and servers in .env without a type. */
final class Warning
{
    public const NOTICE = 'server-kit is in beta. Not recommended for production servers yet.';

    public static function show(Command $command): void
    {
        if ($command->hasOption('json') && $command->option('json')) {
            return;
        }
        $command->line('<fg=yellow>'.self::NOTICE.'</>');
        foreach (ServerList::oldNames() as $n => $name) {
            $command->line("<fg=yellow>.env: SERVER_KIT_{$n}_NAME={$name} is the old spelling: rename it SERVER_KIT_{$n}_ALIAS={$name} (server-kit does the next time it changes .env).</>");
        }
        foreach (ServerList::untyped() as $n => $alias) {
            $command->line("<fg=yellow>.env: {$alias} has no SERVER_KIT_{$n}_TYPE, so it's a laravel-caddy. Add SERVER_KIT_{$n}_TYPE=laravel-caddy (or another type: composer server config --all); server-kit adds it the next time it changes .env.</>");
        }
    }
}
