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
        foreach ((new ServerRepository((array) config('server-kit', [])))->strayOverrides() as $name => $suggestion) {
            $command->line("<fg=yellow>config/server-kit.php: overrides for '{$name}' apply to no server, so its settings (services, firewall rules, ...) are not used.{$suggestion}</>");
        }
    }
}
