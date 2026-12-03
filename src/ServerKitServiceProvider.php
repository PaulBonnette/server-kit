<?php

namespace PaulBonnette\ServerKit;

use Illuminate\Support\ServiceProvider;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;

class ServerKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/server-kit.php', 'server-kit');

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

        $this->publishes([
            __DIR__.'/../config/server-kit.php' => config_path('server-kit.php'),
        ], 'server-kit-config');

        $this->commands([
            Console\ListCommand::class,
            Console\SshCommand::class,
            Console\RunCommand::class,
            Console\HealthCommand::class,
            Console\AuditCommand::class,
            Console\UserCommand::class,
            Console\SetupCommand::class,
        ]);
    }
}
