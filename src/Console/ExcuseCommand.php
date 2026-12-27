<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Health\Excuse;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Say why a check that doesn't pass is all right on a server: it is excused (no problem), or its failure becomes a
 * warning. Kept in .env (see Excuse), and shown by health every time. In a terminal it asks for the check and the reason.
 * --remove takes an excuse out again.
 */
class ExcuseCommand extends Command
{
    use FirstServer;
    use PicksFromLists;

    /** Set while another command offers the excuse: its own output has the notice already. */
    public const OFFERED = 'server-kit.excuse_offered';

    protected $signature = 'server:excuse
        {words?* : (not used: every value has its own option)}
        {--server= : Server name, or all (left out: your only one, or it asks)}
        {--check= : The check, by its name in health, e.g. sitemap}
        {--reason= : Why that is all right. Always needed, and always shown by health}
        {--until= : The last day it counts, e.g. 2027-03-01, or forever (left out: one month from today)}
        {--as=excused : excused (no problem) or warning (a failure becomes a warning)}
        {--remove : Remove the excuse: the check counts again (without --check it lists what is excused)}';

    protected $description = 'Excuse a health check on a server, or remove an excuse';

    /** The first line under "Usage" in the help: examples say more than "[options] [--]". */
    #[\Override]
    public function getSynopsis(bool $short = false): string
    {
        return 'Excuse a check       composer server excuse --server=NAME --check=CHECK';
    }

    /** @return list<string> the lines below it */
    #[\Override]
    public function getUsages(): array
    {
        return [
            'Only a warning       composer server excuse --server=NAME --check=CHECK --as=warning',
            'Remove an excuse     composer server excuse --server=NAME --check=CHECK --remove',
        ];
    }

    public function handle(ServerRepository $servers, HealthRunner $runner): int
    {
        config(self::OFFERED) || Warning::show($this);
        if ($this->output instanceof MarkedOutputStyle) {
            $this->output->tight = true;
        }

        $all = $servers->all();
        $name = strtolower(trim((string) $this->option('server')));
        if ($this->argument('words') !== []) {
            return $this->stop('Say what each value is: '.implode(' ', $this->argument('words')).' could mean anything.', $name ?: array_key_first($all));
        }
        $as = strtolower(trim((string) $this->option('as')));
        $remove = (bool) $this->option('remove');
        if ($as === 'normal') {
            return $this->stop('--as=normal is now called --remove.', $name ?: array_key_first($all), strtolower(trim((string) $this->option('check'))) ?: 'CHECK', '--remove');
        }
        if (! in_array($as, ['excused', 'warning'], true)) {
            return $this->stop("--as={$as} isn't one of these: excused (no problem) or warning (a failure becomes a warning).", $name ?: array_key_first($all));
        }
        if ($remove && ($this->option('reason') !== null || $this->option('until') !== null || $this->input->hasParameterOption('--as'))) {
            return $this->stop('--remove takes the excuse out, so it goes without --reason, --until and --as. Nothing was changed.', $name ?: array_key_first($all), strtolower(trim((string) $this->option('check'))) ?: 'CHECK', '--remove');
        }
        $month = LocalTime::now()->addMonthNoOverflow()->format('Y-m-d');
        $until = self::until((string) ($this->option('until') ?? $month));
        if ($until === null) {
            return $this->stop("--until={$this->option('until')} must be a day from today on, written as {$month}, or forever.", $name ?: array_key_first($all));
        }

        if ($name === '') {
            $name = count($all) === 1 || ! $this->input->isInteractive()
                ? (count($all) === 1 ? (string) array_key_first($all) : '')
                : strtolower(trim((string) $this->ask('Which server ('.implode(', ', array_keys($all)).', or all)')));
        }
        // all: every server in this project's .env (a listed folder's servers are in its own).
        $forAll = $name === 'all';
        $servers = $forAll
            ? array_filter($all, fn (Server $s) => (string) $s->setting('home', '') === '')
            : array_filter([$name => $all[$name] ?? null]);
        if ($servers === []) {
            return $this->stop(($name === '' ? 'Say which server with --server.' : ($forAll ? 'There is no server in this .env.' : "No server is called {$name}.")).' Yours: '.($all === [] ? 'none yet' : implode(', ', array_keys($all)).', or all').'.', array_key_first($all));
        }
        $where = $forAll ? 'all servers' : $name;

        $env = $forAll ? EnvFile::path($this->laravel) : EnvFile::pathFor($this->laravel, $servers[$name]);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        if (! $forAll && EnvFile::serverIndex($content, $name) === null) {
            return $this->stop("{$name} isn't in .env (no SERVER_KIT_n_ALIAS={$name} line), and that is where excuses are kept.", $name);
        }

        $check = strtolower(trim((string) $this->option('check')));
        if ($check === '' && $remove) {
            $excused = $this->excusesOf($servers, $forAll);
            if ($excused === []) {
                $others = $forAll ? [] : array_keys($this->excusesOf($servers, true));
                $this->line("  Nothing is excused on {$where}".($others === [] ? '.' : ' alone. For all servers: '.implode(', ', $others).'  <fg=gray>(composer server excuse --server=all --remove)</>'));

                return self::SUCCESS;
            }
            if (! $this->input->isInteractive()) {
                return $this->stop('Say which excuse with --check. Excused on '.$where.': '.implode(', ', array_keys($excused)).'.', $name, (string) array_key_first($excused), '--remove');
            }
            $check = $this->pick('Which excuse to remove', ['leave' => 'Leave as is'] + $excused, 'leave');
            if ($check === 'leave') {
                $this->line('  Nothing was changed.');

                return self::SUCCESS;
            }
        }
        if ($check === '' && $this->input->isInteractive()) {
            $check = $this->askCheck($servers, $runner);
        }
        $lines = array_map(fn (string $part) => Excuse::key($check).$part, ['', ...array_map(fn ($part) => "_{$part}", Excuse::PARTS)]);
        $has = $check !== '' && preg_match('/^[a-z0-9-]+$/D', $check) === 1
            && array_filter($lines, fn (string $line) => EnvFile::hasServerValue($content, $name, $line)) !== [];
        $checks = array_values(array_unique(array_merge(...array_values(array_map(fn (Server $s) => array_map(fn ($c) => $c->name(), $runner->checksFor($s)), $servers)))));
        sort($checks);
        // An excuse for a check this server doesn't run (any more) can still be taken out.
        if (! in_array($check, $checks, true) && ! ($remove && $has)) {
            return $this->stop(($check === '' ? 'Say which check with --check.' : ($forAll ? 'No server has a check' : "{$name} has no check")." called {$check}.").' '.($forAll ? 'The' : 'Its').' checks: '.implode(', ', $checks).'.', $name);
        }
        if ($remove && ! $has) {
            if (! $forAll && isset($servers[$name]->setting('excuses', [])[$check])) {
                return $this->stop("{$check} is excused for all servers, not for {$name} alone, so nothing was changed. Remove it for all of them, then excuse the others by name.", 'all', $check, '--remove');
            }
            $this->line("  {$check} has no excuse on {$where}: nothing changed.");

            return self::SUCCESS;
        }
        // Always from scratch, so nothing of an older excuse stays behind.
        $new = $content;
        foreach ($lines as $line) {
            $new = (string) EnvFile::removeServerValue($new, $name, $line);
        }

        $color = $remove ? 'green' : Status::Excused->color();
        if ($remove) {
            $said = "excuse removed: {$check} ".(! $forAll && EnvFile::hasServerValue($content, 'all', Excuse::key($check))
                ? 'now has the one for all servers  <fg=gray>(composer server excuse --server=all --check='.$check.' --remove)</>'
                : 'counts again'.($forAll ? ' on all servers' : ''));
        } else {
            $onlyWarning = in_array($check, Excuse::ONLY_WARNING, true);
            if ($onlyWarning && $as === 'excused' && $this->input->hasParameterOption('--as')) {
                return $this->stop("{$check} can only become a warning: it looks for several kinds of leak, and a new one must not go unnoticed. Leave --as out, or use --as=warning.", $name, $check);
            }
            $warning = $onlyWarning || $as === 'warning';
            $reason = (string) $this->option('reason');
            if ($this->option('reason') === null && $this->input->isInteractive()) {
                $reason = (string) $this->ask('Why excused');
                $askUntil = $this->option('until') === null;
            }
            $reason = Excuse::clean($reason);
            if (! Excuse::isReason($reason)) {
                return $this->stop('No reason, no excuse: nothing was changed. Say why it is all right, so you can judge later whether that is still true.', $name, $check);
            }
            while ($askUntil ?? false) {
                $until = self::until((string) $this->ask('Until what date (YYYY-MM-DD) or forever', $month));
                if ($until !== null) {
                    break;
                }
                $this->line("  <fg=red>✗</> A day from today on, such as {$month}, or forever.");
            }
            $values = array_filter([
                // In double quotes, as Laravel reads .env: a \, " or $ in the reason stays what it is.
                $lines[0] => '"'.addcslashes($reason, '\\"$').'"',
                "{$lines[0]}_AS" => $warning ? 'warning' : null,
                "{$lines[0]}_SINCE" => LocalTime::date('Y-m-d'),
                "{$lines[0]}_UNTIL" => $until === 'forever' ? null : $until,
            ], fn ($value) => $value !== null);
            foreach ($values as $line => $value) {
                $new = (string) EnvFile::setServerValue($new, $name, $line, $value);
            }
            $named = trim((string) $this->option('server')) !== '' && trim((string) $this->option('check')) !== '';
            $said = ($named ? '' : "{$check} on {$where}: ").($warning ? 'only a warning ' : "<fg={$color}>excused</> ").($until === 'forever' ? $until : "until {$until}")
                .'  <fg=gray>(to remove it: '.($named ? 'add --remove' : 'composer server excuse --server='.($forAll ? 'all' : $name)." --check={$check} --remove").')</>';
        }

        if (@file_put_contents($env, $new) === false) {
            return $this->stop("Couldn't write {$env}, so nothing was changed. See who owns it: ls -l {$env}", $name, $check);
        }
        self::loadServersFrom($new, $forAll ? '' : (string) $servers[$name]->setting('home', ''));
        $this->line("  <fg={$color}>✓</> {$said}");

        return self::SUCCESS;
    }

    /**
     * What is excused, for the list: each check with its reason and last day. A server's own, or those for all.
     *
     * @param  array<string, Server>  $servers
     * @return array<string, string>
     */
    private function excusesOf(array $servers, bool $forAll): array
    {
        $found = [];
        foreach ($servers as $server) {
            foreach ((array) $server->setting('excuses', []) as $check => $env) {
                if (isset($env['all']) === $forAll) {
                    $found[(string) $check] = Excuse::from($env, (string) $check);
                }
            }
        }
        ksort($found);
        $width = max([0, ...array_map(strlen(...), array_keys($found))]);
        $listed = [];
        foreach ($found as $check => $excuse) {
            $until = $excuse->until === null ? 'forever' : ($excuse->ended ? 'ended ' : 'until ').$excuse->until;
            $reason = $excuse->reason === '' ? 'no reason given' : OutputFormatter::escape($excuse->reason);
            $listed[$check] = str_pad($check, $width)."  {$reason}  <fg=gray>({$until})</>";
        }

        return $listed;
    }

    /** A day from today on, or forever; null for anything else. */
    private static function until(string $typed): ?string
    {
        $typed = strtolower(trim($typed));
        if (in_array($typed, Excuse::FOREVER, true)) {
            return 'forever';
        }

        return Excuse::isDate($typed) && $typed >= LocalTime::date('Y-m-d') ? $typed : null;
    }

    /**
     * Which one: those that don't pass now are most likely meant.
     *
     * @param  array<string, Server>  $servers
     */
    private function askCheck(array $servers, HealthRunner $runner): string
    {
        $this->line('  Looking at which checks of '.implode(', ', array_keys($servers))." don't pass now …");
        $names = [];
        $away = null;
        foreach ($runner->run($servers) as $report) {
            $away ??= $report->reachable ? null : (string) $report->error;
            $names = [...$names, ...array_diff(array_keys($report->problems()), HealthRunner::OWN_ROWS)];
        }
        $names = array_values(array_unique($names));
        if ($away !== null) {
            $this->line('  <fg=yellow>!</> '.strtok($away, "\n"));
        } elseif ($names === []) {
            $this->line('  <fg=green>✓</> They all pass: there is nothing to excuse now.');
        }

        return strtolower(trim((string) $this->ask('Which check'.($names === [] ? '' : ' (not passing now: '.implode(', ', $names).')'), count($names) === 1 ? $names[0] : null)));
    }

    /** What is wrong, and a whole command that works. */
    private function stop(string $message, int|string|null $server, string $check = 'backups', string $how = '--reason="the host makes backups"'): int
    {
        $this->components->error("{$message}\nExample: composer server excuse --server=".($server ?? 'NAME')." --check={$check} {$how}");

        return self::FAILURE;
    }
}
