<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Deploy\Standards;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/** How `deploy` and `check` show the checks, say what failed and offer to fix it. */
trait ReportsChecks
{
    private function checkStep(): \Closure
    {
        return fn (string $step) => str_starts_with($step, '!')
            ? $this->line('  <fg=yellow>!</> '.substr($step, 1))
            : $this->line("  <fg=gray>…</> {$step}");
    }

    /**
     * Shows that a long step is working: on a terminal one line that changes (seconds, and the last thing it printed),
     * otherwise a line every 30 seconds. When it ends, how long it took.
     */
    private function checkProgress(): \Closure
    {
        $live = ! $this->output->isVerbose();
        $tty = $this->output->isDecorated() && function_exists('stream_isatty') && @stream_isatty(STDOUT);
        $shown = false;
        $width = $tty ? max(40, (int) @exec('tput cols 2>/dev/null') ?: 100) - 8 : 100;

        return function (string $event, string $command, int $seconds, string $last, ?int $usually = null) use ($live, $tty, $width, &$shown): void {
            $time = $seconds >= 60 ? intdiv($seconds, 60).'m '.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT).'s' : "{$seconds}s";
            if ($event === 'done') {
                $tty && $shown && $this->output->write("\r\033[K", false, OutputInterface::OUTPUT_RAW);
                $shown = false;
                $this->line("  <fg=green>✓</> {$command} <fg=gray>({$time})</>");

                return;
            }
            if (! $live) {
                return;   // -v shows all of its output instead
            }
            if ($tty) {
                $text = mb_substr("still running, {$time}".($usually !== null ? ' of '.\PaulBonnette\ServerKit\Deploy\CheckTimings::say($usually) : '').($last !== '' ? ' · '.$last : ''), 0, $width);
                $this->output->write("\r\033[K  \033[90m… {$text}\033[0m", false, OutputInterface::OUTPUT_RAW);
                $shown = true;
            } elseif ($seconds % 30 === 0) {
                $this->line("  <fg=gray>… still running ({$time}".($usually !== null ? ', usually '.\PaulBonnette\ServerKit\Deploy\CheckTimings::say($usually) : '').')'.($last !== '' ? ': '.mb_substr($last, 0, 90) : '').'</>');
            }
        };
    }

    private function checkOutput(): ?\Closure
    {
        return $this->output->isVerbose() ? fn (string $data) => $this->output->write($data, false, OutputInterface::OUTPUT_RAW) : null;
    }

    /**
     * @param  array{command: string, output: string}  $failure
     * @param  string  $result  what didn't happen
     * @param  string  $then  what to do after fixing
     * @param  string|null  $home  the project's folder on this computer
     */
    private function reportFailure(array $failure, string $result, string $then, ?string $home): void
    {
        ['command' => $command, 'output' => $output] = $failure;
        $this->newLine();
        $this->output->writeln($output, OutputInterface::OUTPUT_RAW);
        $this->components->error("{$command} failed, so {$result}.");

        if (str_starts_with($command, 'CI for ')) {
            $this->line("  Fix what CI reports, or wait for it to finish, then {$then} again.");
            $then === 'deploy' && $this->line('  To deploy without CI: composer server deploy --skip-ci');

            return;
        }
        $where = $home ?? 'that project';
        $next = match ($then) {
            'push' => 'git push',
            'check' => 'composer server check',
            default => 'git push && composer server deploy',
        };
        $commit = 'git commit -am "Format code" && '.$next;
        match ($command) {
            Standards::PINT => $this->line("  The code isn't formatted. To fix it:\n    cd ".($home === null ? '<that project>' : Folder::path($home))." && vendor/bin/pint\n    {$commit}"),
            'PHPStan level' => $this->line("  Then {$then} again."),
            default => $this->line("  Run it in {$where}, fix what it reports, then commit and {$then} again:\n    {$command}"),
        };
        if ($command === Standards::PINT) {
            $this->offerFormat($home, $commit);
        } elseif (! $this->output->isVerbose() && $command !== 'PHPStan level') {
            $this->line('  To see everything it prints as it runs: add -v.');
        }
    }

    private function offerFormat(?string $home, string $commit): void
    {
        if ($home === null || ! is_file("{$home}/vendor/bin/pint") || ! $this->input->isInteractive()
            || ($this->hasOption('yes') && $this->option('yes'))
            || ! $this->confirm('Format it now? This changes files in your project on this computer', false)) {
            return;
        }
        $pint = new Process(['vendor/bin/pint'], $home, \PaulBonnette\ServerKit\Deploy\PreDeployChecks::cleanEnvironment(), null, 600);
        $pint->run();
        $this->output->writeln(trim($pint->getOutput().$pint->getErrorOutput()), OutputInterface::OUTPUT_RAW);
        $this->line($pint->isSuccessful()
            ? "  Formatted, not committed yet. Look at the changes (git diff), then:\n    cd ".Folder::path($home)." && {$commit}"
            : '  Pint failed: see above.');
    }
}
