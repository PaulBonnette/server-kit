<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Ssh\Ssh;

use function Laravel\Prompts\select;

class SshCommand extends Command
{
    use FirstServer;
    use Targets;

    protected $signature = 'server:ssh
        {name? : Shortcut for --server}
        {--server= : Server name (asks if left out)}
        {--here : Stay in the home folder instead of the app folder}';

    protected $description = 'Open an SSH session on a server';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        $all = $servers->all();
        if ($all === []) {
            $this->components->error('No servers configured. Add SERVER_KIT_1_ALIAS, SERVER_KIT_1_HOST and SERVER_KIT_1_USER to .env.');

            return self::FAILURE;
        }

        $name = $this->target('name');
        if ($name === null) {
            $name = count($all) === 1
                ? self::onlyServer($this, $all)
                : select('Which server?', array_combine(
                    array_keys($all),
                    array_map(fn ($s) => "{$s->name}  ({$s->destination()}, {$s->type})", $all),
                ));
        }

        $server = $servers->find($name);
        $this->line("  <fg=gray>…</> Connecting to {$server->name} ({$server->destination()})");

        // The project's folder: the folder deploy gives it (from its source).
        $folder = $server->path ?: ($server->app === 'python' ? PythonDeploy::path($server) : null);
        $remote = null;
        if ($folder && ! $this->option('here')) {
            $path = escapeshellarg($folder);
            $remote = "cd {$path} 2>/dev/null && [ -d current ] && cd current; exec \"\$SHELL\" -l";
            $this->line("<fg=gray>Starting in {$folder}.".($server->app === 'laravel' ? " Edit its .env: composer server env {$server->name}" : '').'</>');
        }

        $code = $ssh->interactive($server, $remote);
        if ($code === 255) {   // ssh itself failed (no connection, or the login was refused), not the shell you were in
            $this->newLine();
            $this->components->warn("SSH couldn't log in to {$server->name}. Locked out? ".Access::LOCKED_OUT.". To see why: composer server access --server={$server->name}");
        }

        return $code;
    }
}
