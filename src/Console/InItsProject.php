<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * A server listed from another Laravel project's .env (SERVER_KIT_PROJECTS) is deployed and set up from
 * that project's folder, so the project's own code, config/server-kit.php and server-kit are what count,
 * not this folder's. server-kit says what to run there and stops: it can't move your terminal.
 */
trait InItsProject
{
    /** The exit code when the command has to be run in the server's own project, or null to carry on here. */
    protected function inItsProject(Server $server): ?int
    {
        $folder = Folder::ofOtherProject($server);
        if ($folder === null) {
            return null;
        }
        $project = basename($folder);
        $there = 'cd '.Folder::path($folder).' && ';

        if (! Folder::hasServerKit($folder)) {
            // Without settings of its own nothing is missed by running here.
            $config = "{$folder}/config/server-kit.php";
            if (is_file($config)) {
                $this->components->warn("{$project}'s own settings (".Folder::path($config).") won't be used, because server-kit isn't installed there.");
                $this->line("    <fg=cyan>→ Fix</>    {$there}composer require --dev paulbonnette/server-kit");
            }

            return null;
        }

        $command = implode(' ', [str_replace('server:', 'composer server ', (string) $this->getName()), $server->name, ...$this->given()]);
        $this->newLine();
        $this->line("<options=bold>{$server->name}</> is {$project}'s server, so run this from there. Nothing was done.");
        $this->newLine();
        $this->line("  {$there}{$command}");
        $this->newLine();

        return self::FAILURE;
    }

    /** The options given to this command, to be part of the line to run. @return list<string> */
    private function given(): array
    {
        $options = [];
        foreach ($this->getNativeDefinition()->getOptions() as $name => $option) {
            $value = $name === 'server' ? null : $this->option($name);
            if ($option->acceptValue()) {
                if (is_string($value) && $value !== '') {
                    $options[] = "--{$name}=".(preg_match('/^[\w.@-]+$/', $value) ? $value : escapeshellarg($value));
                }
            } elseif ($value === true) {
                $options[] = "--{$name}";
            }
        }

        return $this->output->isVerbose() ? [...$options, '-v'] : $options;
    }
}
