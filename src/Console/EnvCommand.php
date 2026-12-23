<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Edit the app's .env on a server, as the app user (it belongs to the app user, so the
 * admin user can't edit it directly). When it changed, rebuild the config cache and
 * reload PHP-FPM, because Laravel doesn't read .env once the config is cached. On a Python
 * server it's the project's .env, edited as the project's user; its running programs restart.
 */
class EnvCommand extends Command
{
    use FirstServer;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:env
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--no-cache : Don\'t rebuild the config cache after a change (composer server cache does it later)}';

    protected $description = "Edit the app's .env on a server as its user; if it changed, the app is made to use it";

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'env')) {
            return self::FAILURE;
        }
        $python = $server->app === 'python';
        if (! in_array($server->app, ['laravel', 'python'], true) || $server->path === null) {
            $this->components->error("{$server->name} is a {$server->type} server without an app, so there is nothing for this to do. To look at it: composer server health {$server->name}");

            return self::FAILURE;
        }
        if (! $this->input->isInteractive()) {
            $this->components->error('This opens an editor: run it in a terminal.');

            return self::FAILURE;
        }

        $before = $this->checksum($ssh, $server);
        if ($before === null) {
            return self::FAILURE;
        }
        if ($before === 'none') {
            $this->components->error("{$server->name} has no .env yet: deploy makes it. composer server deploy {$server->name}");

            return self::FAILURE;
        }

        $user = self::user($server);
        $this->line("<fg=gray>Editing {$server->path}/.env as {$user}. Save and quit the editor when done (nano: Ctrl+O, Enter, Ctrl+X).</>");
        if ($ssh->interactive($server, self::editCommand($server)) !== 0) {
            $this->components->error("The editor didn't finish cleanly: the .env may not have been saved. Nothing else was changed.");

            return self::FAILURE;
        }

        $after = $this->checksum($ssh, $server);
        if ($after === null) {
            return self::FAILURE;
        }
        if ($after === $before) {
            $this->components->info('No change: the .env is as it was.');

            return self::SUCCESS;
        }

        if ($python) {
            // Timer-run programs read it on their next run; the ones that keep running need a restart.
            if ($this->remote($ssh, $server, PythonDeploy::restart($server)) === null) {
                return self::FAILURE;
            }
            $this->components->info('The .env is saved and the programs use it.');

            return self::SUCCESS;
        }

        if ($this->option('no-cache')) {
            $this->line("The .env changed. The app keeps its old values until: composer server cache {$server->name}");

            return self::SUCCESS;
        }

        $this->line('The .env changed: rebuilding the config cache so the app uses it.');

        return $this->call('server:cache', ['--server' => $server->name]);
    }

    /** The command that opens .env in the editor ($EDITOR, else nano) as the app user, in the app folder. */
    public static function editCommand(\PaulBonnette\ServerKit\Servers\Server $server): string
    {
        return 'cd '.escapeshellarg((string) $server->path).'; [ -d current ] && cd current; exec sudo -n -u '
            .escapeshellarg(self::user($server)).' "${EDITOR:-nano}" .env';
    }

    /** Who the .env belongs to: the app user, or on a Python server the project's user. */
    private static function user(\PaulBonnette\ServerKit\Servers\Server $server): string
    {
        return $server->app === 'python' ? PythonDeploy::user($server) : Provision::appUser($server);
    }

    private function checksum(Ssh $ssh, \PaulBonnette\ServerKit\Servers\Server $server): ?string
    {
        $out = $this->remote($ssh, $server, DeployScripts::envChecksum((string) $server->path), quiet: true);

        return $out === null ? null : (self::pairs($out)['env_sum'] ?? null);
    }
}
