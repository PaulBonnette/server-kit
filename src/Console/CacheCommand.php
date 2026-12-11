<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Rebuild Laravel's config cache on a server, as the app user, then reload PHP-FPM.
 * Run it after .env changes: with a config cache Laravel doesn't read .env, so the
 * app keeps the old values until this runs. (composer server env does it for you.)
 */
class CacheCommand extends Command
{
    use FirstServer;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:cache
        {server-name? : Shortcut for --server}
        {--server= : Server name}';

    protected $description = "Rebuild Laravel's config cache on a server, after its .env changed";

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'cache')) {
            return self::FAILURE;
        }
        if ($server->app !== 'laravel' || $server->path === null) {
            $this->components->error("{$server->name} is a {$server->type} server".($server->app === 'laravel' ? ' without an app folder (SERVER_KIT_n_PATH)' : ": the config cache is Laravel's").'.');

            return self::FAILURE;
        }

        $user = Provision::appUser($server);
        if ($this->remote($ssh, $server, DeployScripts::asUser($user, DeployScripts::configCache($server->path)), timeout: 300) === null
            || $this->remote($ssh, $server, DeployScripts::reloadPhp()) === null) {
            return self::FAILURE;
        }

        $this->components->info("{$server->name}: the app uses its .env as it is now.");

        return self::SUCCESS;
    }
}
