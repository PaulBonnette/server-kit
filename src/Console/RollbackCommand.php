<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\History;
use PaulBonnette\ServerKit\Deploy\SiteCheck;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\BasicAuth;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Put a Laravel server's code back at an earlier deploy. Every deploy is noted on the server (inside .git): when,
 * which commit, which migrations it ran. A rollback puts the code back at the deploy before the current one (or at
 * --to=COMMIT), reinstalls Composer packages and Laravel's caches around it, restarts the queue workers and PHP-FPM.
 * Migrations are NOT undone (that can lose data): it says which ran since, so you can decide.
 */
class RollbackCommand extends Command
{
    use FirstServer;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:rollback
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--to= : Go back to this commit (the first 7 or more characters), a deploy listed by --list}
        {--list : Only show the deploys the server remembers}
        {--yes : Do not ask}
        {--auto : Used by deploy after a failed one: stop if migrations ran, and say so}';

    protected $description = 'Put a Laravel server back at its previous deploy (the code; migrations are not undone)';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'rollback')) {
            return self::FAILURE;
        }
        if ($server->app !== 'laravel' || $server->path === null) {
            $this->components->error("{$server->name} is a {$server->type} server".($server->app === 'laravel' ? ' without an app' : ': rollback is for Laravel servers').'.');

            return self::FAILURE;
        }
        $user = Provision::appUser($server);
        $branch = $server->branch;

        $out = $this->remote($ssh, $server, DeployScripts::asUser($user, DeployScripts::history($server->path)), quiet: true, timeout: 120);
        if ($out === null) {
            return self::FAILURE;
        }
        $history = History::parse($out);
        if ($history->layout !== 'git') {
            $this->components->error($history->layout === 'symlink'
                ? "{$server->name} keeps its releases in a 'current' symlink that server-kit doesn't manage, so it can't switch them. Point the symlink at the release you want."
                : "{$server->name}'s code isn't a git clone (it was copied from a folder), so there is nothing to go back to. Deploy the older version of the folder again.");

            return self::FAILURE;
        }

        if ($this->option('list')) {
            return $this->show($history);
        }

        $target = $history->target($this->option('to'));
        if ($target === null) {
            $this->components->error($this->option('to')
                ? "{$this->option('to')} is not a deploy {$server->name} remembers. See them: composer server rollback {$server->name} --list"
                : "{$server->name} remembers no earlier deploy to go back to. Each deploy is noted from now on (see them: composer server rollback {$server->name} --list).");

            return self::FAILURE;
        }
        if ($target['commit'] === $history->head) {
            $this->components->info("{$server->name} is already at ".substr($target['commit'], 0, 7).'.');

            return self::SUCCESS;
        }
        if ($history->dirty > 0) {
            $this->components->error("Files were changed on {$server->name} and would be lost. Look: composer server run {$server->name} -- 'cd {$server->path} && git status --short'. Undo them: git checkout -- .");

            return self::FAILURE;
        }

        $after = $history->migrationsAfter($target['commit']);
        $short = substr($target['commit'], 0, 7);
        $this->newLine();
        $this->line("<options=bold>{$server->name}</> is at ".substr($history->head, 0, 7).($this->subject($history, $history->head) !== '' ? ' ('.$this->subject($history, $history->head).')' : '').'.');
        $this->line("It goes back to <options=bold>{$short}</> ({$target['subject']}), deployed ".LocalTime::date('Y-m-d H:i', $target['time']).'.');
        if ($after !== []) {
            $this->components->warn(count($after).' migration'.(count($after) === 1 ? '' : 's').' ran since, and stay: '.implode(', ', array_slice($after, 0, 5)).(count($after) > 5 ? ', …' : '').'. '
                .'The older code will run on the newer database. That is usually fine when they only added things. If one removed or renamed something the older code needs, undo it yourself: '
                ."composer server run {$server->name} -- 'cd {$server->path} && sudo -u {$user} php artisan migrate:rollback --step=".count($after)."' (this can delete data).");
            if ($this->option('auto')) {
                $this->line("Not rolled back by itself, because of that. When you've looked: composer server rollback {$server->name}");

                return self::FAILURE;
            }
        }
        if (! $this->option('yes') && ! $this->confirm('Roll back?', false)) {
            return self::FAILURE;
        }

        $this->newLine();
        foreach ([
            DeployScripts::asUser($user, DeployScripts::rollback($server->path, $branch !== '' ? $branch : $history->branch, $target['commit'])),
            DeployScripts::asUser($user, DeployScripts::removeEditorCopies($server->path)),
            DeployScripts::database($server->path, $server->name),
            DeployScripts::asUser($user, DeployScripts::install($server->path, 'rollback', $server->name, (array) $server->setting('standards.php.extensions', []))),
            Provision::storagePermissions($server),
            DeployScripts::reloadPhp(),
        ] as $script) {
            if ($this->remote($ssh, $server, $script, timeout: 1200) === null) {
                $this->components->error("The rollback stopped part way: {$server->name} may be between two versions. Fix what it says, then run it again; or deploy: composer server deploy {$server->name}");

                return self::FAILURE;
            }
        }

        $this->newLine();
        $this->components->info("Rolled {$server->name} back to {$short}.");
        $this->line("  The front-end files stay as the last deploy built them. {$server->name} is now behind {$server->branch}, so health warns until you fix the problem and deploy again.");

        return $this->site($server) ? self::SUCCESS : self::FAILURE;
    }

    private function show(History $history): int
    {
        if ($history->deploys === []) {
            $this->line('No deploys remembered yet: each one is noted from now on.');

            return self::SUCCESS;
        }
        $rows = [];
        foreach (array_reverse($history->deploys) as $d) {
            $rows[] = [
                LocalTime::date('Y-m-d H:i', $d['time']),
                substr($d['commit'], 0, 7).($d['commit'] === $history->head ? ' ← now' : ''),
                $d['kind'] === 'rollback' ? 'rollback' : 'deploy',
                $d['migrations'] === [] ? '' : count($d['migrations']).' migration'.(count($d['migrations']) === 1 ? '' : 's'),
                $d['subject'],
            ];
        }
        $this->table(['When', 'Commit', '', 'Ran', 'What'], $rows);

        return self::SUCCESS;
    }

    private function subject(History $history, string $commit): string
    {
        foreach (array_reverse($history->deploys) as $d) {
            if ($d['commit'] === $commit) {
                return $d['subject'];
            }
        }

        return '';
    }

    /** What a visitor gets now. */
    private function site(Server $server): bool
    {
        if ($server->url === null) {
            return true;
        }
        try {
            $code = BasicAuth::apply(Http::timeout(15), $server)->withoutRedirecting()->get($server->url)->status();
            $ok = $code >= 200 && $code < 400;
            $this->line(($ok ? '<fg=green>✓</>' : '<fg=red>✗</>')." <options=bold>{$server->url}</> ".SiteCheck::status($code));

            return $ok;
        } catch (\Throwable $e) {
            $this->line("<fg=red>✗</> <options=bold>{$server->url}</> ".SiteCheck::fetchError($e->getMessage())[1]);

            return false;
        }
    }
}
