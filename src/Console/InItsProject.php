<?php

namespace PaulBonnette\ServerKit\Console;

use Dotenv\Dotenv;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * A server picked from another Laravel project's .env (SERVER_KIT_PROJECTS) is deployed and set up from
 * that project's folder: server-kit goes there and runs the same command, so the project's own code,
 * config/server-kit.php and server-kit are what count, not this folder's.
 */
trait InItsProject
{
    /** Run this command in the server's own project: its exit code, or null to carry on here. */
    protected function inItsProject(Server $server): ?int
    {
        $folder = (string) $server->setting('home', '');
        // No 'home': the server is this project's own. Not Laravel: nothing to run there.
        if ($folder === '' || config('server-kit.stay_here') || ! is_file("{$folder}/artisan") || realpath($folder) === realpath($this->laravel->basePath())) {
            return null;
        }
        $folder = (string) realpath($folder);   // listed as ../shop: said, and typed, in full
        $project = basename($folder);
        $mine = "{$this->getName()} {$server->name}";
        $same = 'cd '.ProjectRun::path($folder).' && composer server '.str_replace('server:', '', $mine);

        if (! is_file("{$folder}/vendor/paulbonnette/server-kit/composer.json")) {
            $this->components->warn("{$server->name} is {$project}'s server, but server-kit isn't installed in {$folder}, so this runs here: "
                ."{$project}'s config/server-kit.php is not used. To use it: cd ".ProjectRun::path($folder).' && composer require paulbonnette/server-kit:dev-main');

            return null;
        }

        $this->components->info("{$server->name} is {$project}'s server: running this in {$folder}, with its code and settings.");
        $this->line("  <fg=gray>The same as: {$same}</>");
        $this->newLine();

        $command = [PHP_BINARY, 'artisan', $this->getName(), $server->name, ...$this->forwarded()];

        return app(ProjectRun::class)->run($command, $folder, $this->environmentFor($folder));
    }

    /** The options given to this command, to give it again there. @return list<string> */
    private function forwarded(): array
    {
        $options = [];
        foreach ($this->getNativeDefinition()->getOptions() as $name => $option) {
            $value = $name === 'server' ? null : $this->option($name);
            if ($option->acceptValue()) {
                if (is_string($value) && $value !== '') {
                    $options[] = "--{$name}={$value}";
                }
            } elseif ($value === true) {
                $options[] = "--{$name}";
            }
        }
        if (! $this->input->isInteractive()) {
            $options[] = '--no-interaction';
        }
        $verbose = match (true) {
            $this->output->isDebug() => '-vvv',
            $this->output->isVeryVerbose() => '-vv',
            $this->output->isVerbose() => '-v',
            default => null,
        };

        return $verbose === null ? $options : [...$options, $verbose];
    }

    /**
     * The environment there: this one without what was read from this folder's .env, which would take
     * the place of the project's own. A setting for every server that its .env lacks still comes from here.
     *
     * @return array<string, string>
     */
    private function environmentFor(string $folder): array
    {
        $read = fn (string $file): array => is_readable($file) ? Dotenv::parse((string) file_get_contents($file)) : [];
        $here = $read($this->laravel->environmentFilePath());
        $there = $read("{$folder}/.env");

        $env = getenv();
        foreach (array_keys($here) as $name) {
            $shared = str_starts_with($name, 'SERVER_KIT_') && $name !== 'SERVER_KIT_PROJECTS' && ! preg_match('/^SERVER_KIT_\d+_/', $name);
            if (! $shared || isset($there[$name])) {
                unset($env[$name]);
            } else {
                $env[$name] = (string) $here[$name];
            }
        }

        // The notice at the top has been shown.
        return ['SERVER_KIT_HANDED_OVER' => '1'] + $env;
    }
}
