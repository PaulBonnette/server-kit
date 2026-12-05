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
        $command->line('<fg=yellow>server-kit is a work in progress. Do not rely on it for servers you care about yet.</>');
        foreach (ServerList::untyped() as $n => $alias) {
            $command->line("<fg=yellow>.env: {$alias} has no SERVER_KIT_{$n}_TYPE, so it's a laravel-website. Add SERVER_KIT_{$n}_TYPE=laravel-website (or another type from config/server-kit.php); server-kit adds it the next time it changes .env.</>");
        }
    }
}
