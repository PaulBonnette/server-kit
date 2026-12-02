<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;

/** The work-in-progress notice, shown once per command. */
final class Warning
{
    public static function show(Command $command): void
    {
        if ($command->hasOption('json') && $command->option('json')) {
            return;
        }
        $command->line('<fg=yellow>server-kit is a work in progress. Do not rely on it for servers you care about yet.</>');
    }
}
