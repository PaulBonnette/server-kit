<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Edit the app's .env on a server, as the app user (it belongs to the app user, so the
 * admin user can't edit it directly). When it changed, rebuild the config cache and
 * reload PHP-FPM, because Laravel doesn't read .env once the config is cached.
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

    protected $description = "Edit the app's .env on a server as the app user; rebuild the config cache if it changed";

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'env')) {
            return self::FAILURE;
        }
        if ($server->app !== 'laravel' || $server->path === null) {
            $this->components->error("{$server->name} is a {$server->type} server".($server->app === 'laravel' ? ' without an app folder (SERVER_KIT_n_PATH)' : ": its .env isn't one composer server env edits yet").'.');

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

        $user = Provision::appUser($server);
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
            .escapeshellarg(Provision::appUser($server)).' "${EDITOR:-nano}" .env';
    }

    private function checksum(Ssh $ssh, \PaulBonnette\ServerKit\Servers\Server $server): ?string
    {
        $out = $this->remote($ssh, $server, DeployScripts::envChecksum((string) $server->path), quiet: true);

        return $out === null ? null : (self::pairs($out)['env_sum'] ?? null);
    }
}
