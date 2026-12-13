<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Deploy\GitRemote;
use PaulBonnette\ServerKit\Deploy\Source;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use Symfony\Component\Process\Process;

/**
 * Every app server says where its code comes from, in .env (SERVER_KIT_n_SOURCE): a server without it is
 * asked once, with both formats shown, and the answer is saved. Used by deploy and setup. Needs FirstServer.
 */
trait AsksSource
{
    /** Does this server (written in .env) still need its SOURCE line? */
    protected static function needsSource(Server $server, string $content): bool
    {
        return in_array($server->app, ['laravel', 'python'], true)
            && Source::of($server)->isOrigin()
            && ! EnvFile::hasServerValue($content, $server->name, 'SOURCE')
            && ! EnvFile::hasServerValue($content, $server->name, 'REPO');
    }

    /** Ask for the source when it is missing and save it; the server as it is now, or null to stop. */
    protected function ensureSource(Server $server): ?Server
    {
        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        if (EnvFile::setServerValue($content, $server->name, 'SOURCE', '') === null || ! self::needsSource($server, $content)) {
            return $server;   // not in .env, or it has one
        }
        $source = $this->askSource($server);
        if ($source === null) {
            return null;
        }
        $content = EnvFile::setServerValue($content, $server->name, 'SOURCE', $source) ?? $content;
        if (@file_put_contents($env, $content) === false) {
            $this->components->warn("Couldn't write .env: the answer applies to this run only.");
        } else {
            $this->components->task('.env: saved', fn () => true);
        }
        self::loadServersFrom($content, (string) $server->setting('home', ''));

        return (new ServerRepository((array) config('server-kit')))->find($server->name);
    }

    /**
     * SERVER_KIT_n_SOURCE for a server that has none: shown both formats, asked until it is one of them.
     * A Laravel app is offered this project's git remote 'origin' (written into .env when taken). Without a terminal nothing is assumed: null, after saying what to add.
     */
    protected function askSource(Server $server): ?string
    {
        \PaulBonnette\ServerKit\Project::use($server);
        $origin = new Process(['git', 'config', '--get', 'remote.origin.url'], \PaulBonnette\ServerKit\Project::path());
        $origin->run();
        $default = $server->app === 'laravel' && $origin->isSuccessful() && GitRemote::parse($origin->getOutput()) !== null ? trim($origin->getOutput()) : null;

        $formats = [
            "  a git address:  git@github.com:you/{$server->name}.git",
            "  a folder here:  ~/{$server->name}",
        ];
        if (! $this->input->isInteractive() || $this->option('yes')) {
            // Always written down: nothing is assumed without a terminal to confirm it.
            $this->components->error("{$server->name} has no source: where does its code come from? Set SERVER_KIT_n_SOURCE in .env to one of:");
            foreach ($formats as $line) {
                $this->line($line);
            }

            return null;
        }

        $this->newLine();
        $this->line("Where does the code for <options=bold>{$server->name}</> come from? Either:");
        foreach ($formats as $line) {
            $this->line($line);
        }
        while (true) {
            $value = trim((string) $this->ask('Source', $default));
            try {
                Source::parse($value);

                return $value;
            } catch (\InvalidArgumentException $e) {
                $this->components->error($e->getMessage());
            }
        }
    }
}
