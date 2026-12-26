<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Health\Excuse;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\ServerRepository;

/** Make a check's failure a warning, or no problem at all, and say why: SERVER_KIT_n_EXCUSE_CHECK in .env (see Excuse). */
class ExcuseCommand extends Command
{
    use FirstServer;

    private const EXAMPLE = '--as=note --reason="the host makes backups"';

    protected $signature = 'server:excuse
        {words?* : (not used: every value has its own option)}
        {--server= : Server name}
        {--check= : The check, by its name in health, e.g. sitemap}
        {--as= : warning (a failure becomes a warning), note (no problem, only shown) or normal (no excuse any more)}
        {--reason= : Why that is all right. Always needed, and always shown by health}
        {--until= : The last day it counts, e.g. 2027-03-01}';

    protected $description = 'Excuse a health check on a server, with the reason why';

    public function handle(ServerRepository $servers, HealthRunner $runner): int
    {
        Warning::show($this);

        $all = $servers->all();
        $name = strtolower(trim((string) $this->option('server')));
        $words = $this->argument('words');
        if ($words !== []) {
            return $this->stop('Say what each value is: '.implode(' ', $words)." could mean anything.\nExample: composer server excuse --server=".(array_key_first($all) ?? 'NAME').' --check=backups '.self::EXAMPLE);
        }
        $server = $all[$name] ?? null;
        if ($server === null) {
            return $this->stop(($name === '' ? 'Say which server with --server.' : "No server is called {$name}.").' Yours: '.(implode(', ', array_keys($all)) ?: 'none yet')
                .".\nExample: composer server excuse --server=".(array_key_first($all) ?? 'NAME').' --check=backups '.self::EXAMPLE);
        }

        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        if (EnvFile::serverIndex($content, $server->name) === null) {
            return $this->stop("{$server->name} isn't in .env (no SERVER_KIT_n_ALIAS={$server->name} line), and that is where excuses are kept.");
        }

        $checks = array_map(fn ($c) => $c->name(), [...$runner->checksFor($server), ...$runner->skippedFor($server)]);
        sort($checks);
        $check = strtolower(trim((string) $this->option('check')));
        // One that is no check (any more) can still be taken out.
        $ends = strtolower(trim((string) $this->option('as'))) === 'normal' && $check !== '' && EnvFile::hasServerValue($content, $server->name, preg_quote(Excuse::key($check), '/'));
        if (! $ends && ! in_array($check, $checks, true)) {
            return $this->stop(($check === '' ? 'Say which check with --check.' : "{$server->name} has no check called {$check}.").' Its checks: '.implode(', ', $checks)
                .".\nExample: composer server excuse --server={$server->name} --check=backups ".self::EXAMPLE);
        }
        $command = "composer server excuse --server={$server->name} --check={$check}";

        $as = strtolower(trim((string) $this->option('as')));
        if (! in_array($as, ['warning', 'warn', 'note', 'normal'], true)) {
            return $this->stop(($as === '' ? 'Say what it becomes with --as.' : "'{$as}' isn't one of them.").' Use --as=warning (a failure becomes a warning), --as=note (no problem, only shown) or --as=normal (no excuse any more).'
                ."\nExample: {$command} ".self::EXAMPLE);
        }

        $key = Excuse::key($check);

        if ($as === 'normal') {
            if (! EnvFile::hasServerValue($content, $server->name, $key)) {
                $this->line("  {$check} has no excuse on {$server->name}: nothing changed.");

                return self::SUCCESS;
            }
            $content = (string) EnvFile::removeServerValue($content, $server->name, $key);
            $said = "{$check} on {$server->name} counts again: its excuse is gone from .env";
        } else {
            $reason = (string) $this->option('reason');
            if ($this->option('reason') === null && $this->input->isInteractive()) {
                $reason = (string) $this->ask("Why is it all right that {$check} doesn't pass on {$server->name}");
            }
            if (! Excuse::isReason($reason)) {
                return $this->stop("No reason, no excuse: nothing was changed. Say why it is all right, so you can judge later whether that is still true.\nExample: {$command} --as={$as} --reason=\"done elsewhere\"");
            }
            $until = $this->option('until') === null ? null : trim((string) $this->option('until'));
            if ($until !== null && (! Excuse::isDate($until) || $until < date('Y-m-d'))) {
                return $this->stop("--until={$until} must be a day from today on, written as ".date('Y-m-d', strtotime('+90 days')).'.');
            }
            if ($as === 'note' && in_array($check, Excuse::ONLY_WARNING, true)) {
                return $this->stop("{$check} can only become a warning: it looks for several kinds of leak, and a new one must not go unnoticed.\nUse: {$command} --as=warning --reason=\"why\"");
            }
            $level = $as === 'note' ? Status::Note : Status::Warn;
            $value = Excuse::text($level, $reason, date('Y-m-d'), $until);
            // In double quotes, as Laravel reads .env: a \, " or $ in the reason stays what it is.
            $content = (string) EnvFile::setServerValue($content, $server->name, $key, '"'.addcslashes($value, '\\"$').'"');
            $said = "{$check} on {$server->name}: ".($level === Status::Note ? 'a failure or warning is now a note' : 'a failure is now a warning').($until === null ? '' : ", until {$until}").'. Health shows your reason every time';
        }

        if (@file_put_contents($env, $content) === false) {
            return $this->stop("Couldn't write {$env}, so nothing was changed. See who owns it: ls -l {$env}");
        }
        self::loadServersFrom($content, (string) $server->setting('home', ''));
        $this->line("  <fg=green>✓</> {$said}");
        $this->line("  See it: composer server health --server={$server->name} --check={$check}");

        return self::SUCCESS;
    }

    private function stop(string $message): int
    {
        $this->components->error($message);

        return self::FAILURE;
    }
}
