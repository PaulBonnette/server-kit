<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use Symfony\Component\Process\Process;

/**
 * Which branch deploy puts on a server: show it, or change it (SERVER_KIT_n_BRANCH in .env).
 */
class BranchCommand extends Command
{
    use FirstServer;
    use Targets;

    protected $signature = 'server:branch
        {branch? : The branch to deploy there (leave out to show it)}
        {--server= : Server name}';

    protected $description = 'Show or set the branch deploy puts on a server';

    public function handle(ServerRepository $servers): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers);
        if ($server === null) {
            return self::FAILURE;
        }

        $branch = trim((string) $this->argument('branch'));
        if ($branch === '') {
            $this->line("{$server->name} deploys <options=bold>{$server->branch}</>.");

            return self::SUCCESS;
        }

        \PaulBonnette\ServerKit\Project::use($server);
        $valid = new Process(['git', 'check-ref-format', '--branch', $branch], \PaulBonnette\ServerKit\Project::path());
        $valid->run();
        if (! $valid->isSuccessful() || str_starts_with($branch, '-')) {
            $this->components->error("{$branch} isn't a valid branch name.");

            return self::FAILURE;
        }

        $env = EnvFile::pathFor($this->laravel, $server);
        $content = EnvFile::setServerValue(is_readable($env) ? (string) file_get_contents($env) : '', $server->name, 'BRANCH', $branch);
        if ($content === null || @file_put_contents($env, $content) === false) {
            $this->components->error("Couldn't save it to .env: no SERVER_KIT_n_ALIAS={$server->name} line there, or .env isn't writable.");

            return self::FAILURE;
        }
        $n = EnvFile::serverIndex($content, $server->name);
        $this->components->task(".env: {$server->name} deploys {$branch} (SERVER_KIT_{$n}_BRANCH)", fn () => true);

        $remote = new Process(['git', 'ls-remote', '--heads', 'origin', "refs/heads/{$branch}"], \PaulBonnette\ServerKit\Project::path());
        $remote->setTimeout(30);
        $remote->run();
        if ($remote->isSuccessful() && trim($remote->getOutput()) === '') {
            $this->line("<fg=yellow>!</> {$branch} isn't on origin yet: push it before deploying (git push -u origin {$branch}).");
        }

        return self::SUCCESS;
    }
}
