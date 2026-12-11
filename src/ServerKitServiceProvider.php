<?php

namespace PaulBonnette\ServerKit;

use Illuminate\Support\ServiceProvider;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;

class ServerKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The project's config/server-kit.php only holds what it changes; lay it over the defaults.
        if (! ($this->app instanceof \Illuminate\Contracts\Foundation\CachesConfiguration && $this->app->configurationIsCached())) {
            $config = $this->app['config'];
            $config->set('server-kit', ConfigMerge::merge(
                require __DIR__.'/../config/server-kit.php',
                (array) $config->get('server-kit', []),
            ));
        }

        $this->app->bind(ServerRepository::class, fn ($app) => new ServerRepository($app['config']->get('server-kit', [])));
        $this->app->bind(Ssh::class, fn ($app) => new Ssh(
            (array) $app['config']->get('server-kit.ssh.options', []),
            (string) $app['config']->get('server-kit.ssh.binary', 'ssh'),
        ));
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            Console\ListCommand::class,
            Console\AddCommand::class,
            Console\SshCommand::class,
            Console\EnvCommand::class,
            Console\CacheCommand::class,
            Console\RunCommand::class,
            Console\HealthCommand::class,
            Console\AuditCommand::class,
            Console\LinksCommand::class,
            Console\UserCommand::class,
            Console\SetupCommand::class,
            Console\KeyCommand::class,
            Console\AccessCommand::class,
            Console\DeployCommand::class,
            Console\BranchCommand::class,
            Console\PathCommand::class,
            Console\EditCommand::class,
            Console\ConfigCommand::class,
            Console\InfoCommand::class,
            Console\StatsCommand::class,
            Console\AlertsCommand::class,
            Console\SelftestCommand::class,
        ]);
    }
}
