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
        $folder = (string) $server->setting('home', '');
        // No 'home': the server is this project's own. Not Laravel: nothing can be run there.
        if ($folder === '' || config('server-kit.stay_here') || ! is_file("{$folder}/artisan") || realpath($folder) === realpath($this->laravel->basePath())) {
            return null;
        }
        $folder = (string) realpath($folder);   // listed as ../shop: said, and typed, in full
        $project = basename($folder);
        $there = 'cd '.Folder::path($folder).' && ';

        if (! is_file("{$folder}/vendor/paulbonnette/server-kit/composer.json")) {
            $this->components->warn("{$server->name} is {$project}'s server, but server-kit isn't installed in {$folder}, so this runs here: "
                ."{$project}'s config/server-kit.php is not used. To use it: {$there}composer require paulbonnette/server-kit:dev-main");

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
