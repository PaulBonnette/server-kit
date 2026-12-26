<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\GitIgnore;
use PaulBonnette\ServerKit\Deploy\PrePushHook;
use PaulBonnette\ServerKit\Project;

/** The pre-push check in this project: show it, install it or remove it. */
class HooksCommand extends Command
{
    protected $signature = 'server:hooks {action? : status (default), install, remove, or gitignore (add the lines that keep .env and its copies out of git)}';

    protected $description = 'Check PHPStan, Pint and tests before git push: show, install or remove';

    public function handle(): int
    {
        $hook = new PrePushHook(Project::path());
        $action = (string) ($this->argument('action') ?: 'status');

        if ($action === 'install') {
            if (($problem = $hook->install()) !== null) {
                $this->components->error($problem);

                return self::FAILURE;
            }
            $this->components->info('Installed: git push now checks PHPStan, Pint and the tests first ('.$hook->file().').');

            return self::SUCCESS;
        }
        if ($action === 'remove') {
            $hook->remove()
                ? $this->components->info('Removed: git push no longer checks first. deploy still does.')
                : $this->components->warn("There is no server-kit hook here to remove. A hook of your own is yours to edit.");

            return self::SUCCESS;
        }
        if ($action === 'gitignore') {
            $added = (new GitIgnore(Project::path()))->add();
            if ($added === null) {
                $this->components->error("Couldn't write ".Project::path().'/.gitignore: check who owns it.');

                return self::FAILURE;
            }
            $this->components->info($added === [] ? '.gitignore already keeps .env and its copies out of git.' : 'Added to .gitignore: '.implode(', ', $added).'. Now commit it.');

            return self::SUCCESS;
        }
        if ($action !== 'status') {
            $this->components->error("{$action} isn't something hooks does: status, install, remove or gitignore.");

            return self::FAILURE;
        }

        match ($hook->state()) {
            PrePushHook::INSTALLED => $this->line('<fg=green>✓</> git push checks first ('.$hook->file().').'),
            PrePushHook::MISSING => $this->line("<fg=yellow>!</> No pre-push check: code can be pushed without passing.\n  Install it: composer server hooks install"),
            PrePushHook::OTHER => $this->line('<fg=yellow>!</> There is a pre-push hook of your own without the check ('.$hook->file().").\n  See the line to add: composer server hooks install"),
            default => $this->line('<fg=yellow>!</> '.Project::path()." isn't a git repository: run git init there first."),
        };

        return self::SUCCESS;
    }
}
