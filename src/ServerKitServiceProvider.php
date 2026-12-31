<?php

namespace PaulBonnette\ServerKit;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Support\ServiceProvider;
use PaulBonnette\ServerKit\Console\Components;
use PaulBonnette\ServerKit\Console\MergeProjects;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;

class ServerKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Questions of the server: commands start with a ? (the style leaves every other command alone).
        $this->app->bind(OutputStyle::class, Console\MarkedOutputStyle::class);

        // The project's config/server-kit.php only holds what it changes; lay it over the defaults.
        if (! ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached())) {
            $config = $this->app['config'];
            $config->set('server-kit', ConfigMerge::merge(
                require __DIR__.'/../config/server-kit.php',
                (array) $config->get('server-kit', []),
            ));
        }

        // A failure is shown as a red ✗ and what to do, never as an "ERROR" badge. In server-kit's commands, "INFO" and "WARN" are ✓ and !.
        $this->app->bind(Factory::class, Components::class);

        $this->app->bind(ServerRepository::class, fn ($app) => new ServerRepository($app['config']->get('server-kit', [])));
        $this->app->bind(Ssh::class, fn ($app) => new Ssh(
            (array) $app['config']->get('server-kit.ssh.options', []),
            (string) $app['config']->get('server-kit.ssh.binary', 'ssh'),
        ));
    }

    public function boot(): void
    {
        // SERVER_KIT_PROJECTS: those folders' servers join this one's. A mistake in the list is told when servers are read.
        if ($this->app->runningInConsole()) {
            try {
                config(['server-kit.servers' => MergeProjects::into((array) config('server-kit.servers', []), $this->app->basePath())]);
            } catch (\InvalidArgumentException $e) {
                config(['server-kit.projects_problem' => $e->getMessage()]);
            }
        }
        if (! $this->app->runningInConsole()) {
            return;
        }
        // A name twice, in lower case or that server-kit doesn't have, in this project's .env: told when servers are read, before any server is touched.
        $env = Console\EnvFile::path($this->app);
        if (is_readable($env) && ($problem = Console\EnvFile::keyProblems((string) file_get_contents($env), Console\EnvFile::checkNames(...))) !== null) {
            config(['server-kit.env_problem' => $problem]);
        }

        $this->commands([
            Console\ListCommand::class,
            Console\AddCommand::class,
            Console\SshCommand::class,
            Console\EnvCommand::class,
            Console\CacheCommand::class,
            Console\WorkersCommand::class,
            Console\CertificateCommand::class,
            Console\RollbackCommand::class,
            Console\SkillCommand::class,
            Console\RunCommand::class,
            Console\HealthCommand::class,
            Console\AuditCommand::class,
            Console\BackupsCommand::class,
            Console\VaultCommand::class,
            Console\LinksCommand::class,
            Console\ProbesCommand::class,
            Console\SitemapCommand::class,
            Console\RedisCommand::class,
            Console\SecurityTxtCommand::class,
            Console\ExcuseCommand::class,
            Console\UserCommand::class,
            Console\SetupCommand::class,
            Console\KeyCommand::class,
            Console\AccessCommand::class,
            Console\DeployCommand::class,
            Console\BranchCommand::class,
            Console\EditCommand::class,
            Console\RenameCommand::class,
            Console\ConfigCommand::class,
            Console\InfoCommand::class,
            Console\StatsCommand::class,
            Console\AlertsCommand::class,
            Console\SelftestCommand::class,
            Console\CheckCommand::class,
            Console\HooksCommand::class,
            Console\VersionCommand::class,
        ]);
    }
}
