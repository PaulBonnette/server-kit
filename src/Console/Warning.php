<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerList;

/** The work-in-progress notice, shown once per command, and old .env keys to rename. */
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
    }
}
