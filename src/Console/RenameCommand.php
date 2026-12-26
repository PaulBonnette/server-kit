<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Rename;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Give a server another alias, on the server first and then in .env, so both always agree. Also finishes a rename
 * that was only made in .env by hand: the old name isn't there any more, and the new one is.
 */
class RenameCommand extends Command
{
    use FirstServer;
    use RemoteSteps;

    protected $signature = 'server:rename
        {old-name? : Shortcut for --old}
        {new-name? : Shortcut for --new}
        {--old= : The name it has}
        {--new= : The name it gets (lowercase letters and digits)}
        {--env-only : Change only .env: for a server that isn\'t set up yet, or is gone}
        {--yes : Don\'t ask}';

    protected $description = 'Give a server another name, on the server and in .env';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);
        // Both forms, also mixed: rename website portfolio, --old=website --new=portfolio, website --new=portfolio.
        $names = array_values(array_filter([$this->argument('old-name'), $this->argument('new-name')], fn ($v) => $v !== null));
        $old = $this->option('old') ?? array_shift($names);
        $new = $this->option('new') ?? array_shift($names);
        if ($names !== []) {
            return $this->stop('Too many names. Use: composer server rename --old=NAME --new=NAME');
        }
        if (($old === null || $new === null) && ! $this->input->isInteractive()) {
            return $this->stop('Say both names: composer server rename --old=NAME --new=NAME');
        }
        $old ??= $this->ask('Which server? Its name now ('.implode(', ', array_keys($servers->all())).')');
        $new ??= $this->ask("New name for {$old} (lowercase letters and digits)");
        $old = strtolower(trim((string) $old));
        $new = strtolower(trim((string) $new));
        foreach ([$old, $new] as $name) {
            if (($problem = Server::aliasProblem($name)) !== null) {
                return $this->stop($problem);
            }
        }
        if ($old === $new) {
            return $this->stop("It is already called {$new}.");
        }
        $all = $servers->all();
        $finish = ! isset($all[$old]) && isset($all[$new]);   // .env has the new name already
        if (! $finish && isset($all[$new])) {
            return $this->stop("{$new} is taken: another server in .env has that name.");
        }
        $server = $all[$finish ? $new : $old] ?? null;
        if ($server === null) {
            return $this->stop("No server is called {$old}. Yours: ".(implode(', ', array_keys($all)) ?: 'none yet').'.');
        }
        $envOnly = (bool) $this->option('env-only');
        if (! $envOnly && ($problem = Rename::problem($server)) !== null) {
            return $this->stop("{$problem} Not set up yet? Then only .env has the name: composer server rename --old={$old} --new={$new} --env-only");
        }
        $senders = array_keys(array_filter($all, fn (Server $s) => $s->setting('backup_to') === $old));
        if ($senders !== []) {
            return $this->stop(implode(', ', $senders)." sends its backups to {$old} (SERVER_KIT_n_BACKUP_TO in .env), so {$old} has to keep its name.");
        }

        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        $changed = $finish ? $content : EnvFile::setServerValue($content, $old, 'ALIAS', $new);
        if ($changed === null) {
            return $this->stop("{$old} isn't in .env (no SERVER_KIT_n_ALIAS={$old} line): rename it where it's defined, e.g. config/server-kit.php, then run this again.");
        }
        if (! $finish && ! is_writable($env)) {
            return $this->stop("Can't write {$env}, so nothing was changed. See who owns it: ls -l {$env}");
        }

        // The server's own answer, so an unreachable one is known before the question.
        $look = '';
        if (! $envOnly && ($look = $this->remote($ssh, $server, Rename::database($server))) === null) {
            return $this->serverFailed($old, $new, $finish);
        }

        $this->newLine();
        $this->line("<options=bold>Rename {$old} to {$new}</>".($finish ? ' (.env has the new name already, so only the server is left)' : ''));
        $this->newLine();
        $this->summary($server, $old, $envOnly, $finish, preg_match('/^database=(.+)$/m', $look, $m) === 1 ? trim($m[1]) : null);
        $this->newLine();
        if (! $this->option('yes') && ! $this->input->isInteractive()) {
            return $this->stop("Nothing was changed: there is no terminal to ask in. To rename it without being asked: composer server rename --old={$old} --new={$new} --yes");
        }
        if (! $this->option('yes') && ! $this->confirm('Rename it now?', true)) {
            $this->line('  Nothing was changed.');

            return self::FAILURE;
        }

        // The server first: when that fails, it puts itself back and .env still has the name that is right.
        if (! $envOnly && ! $this->onServer($ssh, $server, $old, $new)) {
            return $this->serverFailed($old, $new, $finish);
        }
        if (! $finish && @file_put_contents($env, $changed) === false) {
            $back = $envOnly || $this->onServer($ssh, $server, $new, $old);

            return $this->stop("Couldn't write {$env}. ".($back ? "Everything is as it was: still called {$old}." : "The server is called {$new} now: put SERVER_KIT_n_ALIAS={$new} in .env yourself."));
        }
        if (! $finish) {
            $this->line("  <fg=green>✓</> .env: {$old} is {$new}");
            config(['server-kit.servers' => array_diff_key((array) config('server-kit.servers', []), [$old => true])]);
            self::loadServersFrom($changed, (string) $server->setting('home', ''));
        }
        $this->newLine();
        $this->line("<fg=green>✓</> <options=bold>{$old} is now called {$new}</>. Use the new name from now on, also in scripts.");
        if (! $envOnly) {
            $this->line("  Check it: composer server health {$new}");
        }

        return self::SUCCESS;
    }

    /** What gets the new name, what stays, and what is left to the user: with the real folder, database and site. */
    private function summary(Server $server, string $old, bool $envOnly, bool $finish, ?string $database): void
    {
        $row = fn (string $label, string $text) => $this->line('  '.str_pad($label, 15).$text);
        if ($envOnly) {
            $row('Renamed:', 'only the alias in .env on this computer');
            $row('Stays as is:', 'everything on the server');
        } else {
            $row('Renamed:', "the web server's site file, queue workers, login alerts".(Rename::renamesHostname($server) ? ', the hostname' : ''));
            $finish || $row('', 'and the alias in .env on this computer');
            $row('Stays as is:', "app folder  {$server->path}");
            $row('', 'database    '.($database ?? 'none yet (the app has no .env on the server)'));
            $server->url === null || $row('', "site        {$server->url}");
        }
        $row('You change:', "your own scripts that say \"{$old}\"");
    }

    private function serverFailed(string $old, string $new, bool $finish): int
    {
        $this->line($finish ? "  .env still says {$new}." : "  .env wasn't changed: it is still called {$old}.");
        $this->line("  <fg=cyan>→ Fix</>  composer server rename --old={$old} --new={$new} --env-only  (only if the server isn't set up yet, or is gone)");

        return self::FAILURE;
    }

    private function onServer(Ssh $ssh, Server $server, string $old, string $new): bool
    {
        $out = $this->remote($ssh, $server, Rename::script($server, $old, $new), timeout: 300);

        return $out !== null && str_contains($out, 'renamed=yes');
    }

    private function stop(string $why): int
    {
        $this->components->error($why);

        return self::FAILURE;
    }
}
