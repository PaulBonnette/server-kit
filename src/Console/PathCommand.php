<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerRepository;

/**
 * Where the app lives on a server: show it, or change it (SERVER_KIT_n_PATH in .env).
 */
class PathCommand extends Command
{
    use FirstServer;
    use Targets;

    protected $signature = 'server:path
        {path? : The app folder on the server, e.g. /var/www/example.com (leave out to show it)}
        {--server= : Server name}';

    protected $description = 'Show or set the app folder on a server';

    public function handle(ServerRepository $servers): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers);
        if ($server === null) {
            return self::FAILURE;
        }

        $path = trim((string) $this->argument('path'));
        if ($path === '') {
            $this->line($server->path === null
                ? "{$server->name} has no app folder yet: deploy asks for one."
                : "{$server->name}'s app folder is <options=bold>{$server->path}</>.");

            return self::SUCCESS;
        }

        $path = rtrim($path, '/');
        if (($problem = self::problem($path)) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }

        $env = $this->laravel->basePath('.env');
        $content = EnvFile::setServerValue(is_readable($env) ? (string) file_get_contents($env) : '', $server->name, 'PATH', $path);
        if ($content === null || @file_put_contents($env, $content) === false) {
            $this->components->error("Couldn't save it to .env: no SERVER_KIT_n_ALIAS={$server->name} line there, or .env isn't writable.");

            return self::FAILURE;
        }
        $n = EnvFile::serverIndex($content, $server->name);
        $this->components->task(".env: {$server->name}'s app folder is {$path} (SERVER_KIT_{$n}_PATH)", fn () => true);

        if ($server->path !== null && $server->path !== $path) {
            $this->line("<fg=yellow>!</> The copy in {$server->path} on {$server->name} stays there: deploy puts the app in {$path} next time.");
        }

        return self::SUCCESS;
    }

    /** Why $path can't be the app folder, or null when it can. */
    /** The usual app folder: /var/www/ and this project's folder name. */
    public static function standard(string $project): string
    {
        return '/var/www/'.(trim((string) preg_replace('/[^a-z0-9.-]+/', '-', strtolower(basename($project))), '-') ?: 'app');
    }

    public static function problem(string $path): ?string
    {
        return match (true) {
            ! str_starts_with($path, '/') || (bool) preg_match('#(^|/)\.\.?(/|$)|[\x00-\x1f]#', $path) => "{$path} isn't a full path: start it with /, e.g. /var/www/example.com",
            substr_count($path, '/') < 2 => "{$path} is a system folder: use a folder inside it, e.g. /var/www/example.com",
            default => null,
        };
    }
}
