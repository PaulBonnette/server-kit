<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Deploy\CheckTimings;
use PaulBonnette\ServerKit\Deploy\PreDeployChecks;
use PaulBonnette\ServerKit\Deploy\Standards;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/** How `deploy` and `check` show the checks, say what failed and offer to fix it. */
trait ReportsChecks
{
    /** The step line that is still open (no newline yet), so its result can be written over it. */
    private ?string $openCheckLine = null;

    /** On a terminal one line changes in place; with -v (its output is on screen) or without a terminal, lines follow each other. */
    private function checkInPlace(): bool
    {
        return ! $this->output->isVerbose() && $this->output->isDecorated() && function_exists('stream_isatty') && @stream_isatty(STDOUT);
    }

    /** A line that never wraps (a wrapped one can't be written over). */
    private function checkFit(string $text): string
    {
        static $columns = null;
        $columns ??= max(40, (int) @exec('tput cols 2>/dev/null') ?: 100);

        return mb_strimwidth($text, 0, $columns - 6, '…');
    }

    private function closeCheckLine(): void
    {
        if ($this->openCheckLine !== null) {
            $this->output->write("\n", false, OutputInterface::OUTPUT_RAW);
            $this->openCheckLine = null;
        }
    }

    private function checkStep(): \Closure
    {
        return function (string $step): void {
            $this->closeCheckLine();
            str_starts_with($step, '!')
                ? $this->line('  <fg=yellow>!</> '.substr($step, 1))
                : $this->line("  <fg=gray>…</> {$step}");
        };
    }

    /**
     * One line a step: "… command" while it runs (on a terminal with the seconds so far and the last thing it printed),
     * then "✓ command (3s)" in its place. Without a terminal there is no rewriting: a line when it starts, one when it
     * ends, and a line every 30 seconds in between.
     */
    private function checkProgress(): \Closure
    {
        $live = ! $this->output->isVerbose();
        $inPlace = $this->checkInPlace();
        $say = fn (?int $s) => $s === null ? '' : CheckTimings::say($s);

        return function (string $event, string $command, int $seconds, string $last, ?int $usually = null) use ($live, $inPlace, $say): void {
            $time = $seconds >= 60 ? intdiv($seconds, 60).'m '.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT).'s' : "{$seconds}s";
            $begin = "\r\033[K";
            if ($event === 'start') {
                $this->closeCheckLine();
                $label = $command.($usually !== null ? ' (usually '.$say($usually).')' : '');
                if ($inPlace) {
                    $this->output->write('  '.$this->checkFit("… {$label}"), false, OutputInterface::OUTPUT_RAW);
                    $this->openCheckLine = $command;
                } else {
                    $this->line("  <fg=gray>…</> {$label}");
                }

                return;
            }
            if ($event === 'done' || $event === 'failed') {
                $mark = $event === 'done' ? '<fg=green>✓</>' : '<fg=red>✗</>';
                if ($this->openCheckLine !== null) {
                    $this->output->write($begin, false, OutputInterface::OUTPUT_RAW);
                    $this->openCheckLine = null;
                }
                $this->line("  {$mark} ".($inPlace ? $this->checkFit("{$command} ({$time})") : "{$command} ({$time})"));

                return;
            }
            if (! $live) {
                return;   // -v shows all of its output instead
            }
            if ($inPlace && $this->openCheckLine !== null) {
                $text = "… {$command}  still running, {$time}".($usually !== null ? ' of '.$say($usually) : '').($last !== '' ? ' · '.$last : '');
                $this->output->write($begin."  \033[90m".$this->checkFit($text)."\033[0m", false, OutputInterface::OUTPUT_RAW);
            } elseif (! $inPlace && $seconds % 30 === 0) {
                $this->line("  <fg=gray>… still running ({$time}".($usually !== null ? ', usually '.$say($usually) : '').')'.($last !== '' ? ': '.mb_substr($last, 0, 90) : '').'</>');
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
        $this->closeCheckLine();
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
        $pint = new Process(['vendor/bin/pint'], $home, PreDeployChecks::cleanEnvironment(), null, 600);
        $pint->run();
        $this->output->writeln(trim($pint->getOutput().$pint->getErrorOutput()), OutputInterface::OUTPUT_RAW);
        $this->line($pint->isSuccessful()
            ? "  Formatted, not committed yet. Look at the changes (git diff), then:\n    cd ".Folder::path($home)." && {$commit}"
            : '  Pint failed: see above.');
    }
}
