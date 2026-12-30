<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\View\Components\Factory;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Laravel's console components with marks instead of badges: ✗ for a failure, and in server-kit's own commands also
 * ✓ and ! where Laravel has "INFO" and "WARN". The rest of the host app's artisan keeps those two.
 * Every `$this->components->error(...)` in the package comes through here, so the message itself says what to run.
 */
class Components extends Factory
{
    public function error(string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL): void
    {
        $this->marked('<fg=red;options=bold>✗</>', $string, $verbosity);
    }

    public function info(string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL): void
    {
        $this->ours() ? $this->marked('<fg=green>✓</>', $string, $verbosity) : parent::__call('info', [$string, $verbosity]);
    }

    public function warn(string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL): void
    {
        $this->ours() ? $this->marked('<fg=yellow>!</>', $string, $verbosity) : parent::__call('warn', [$string, $verbosity]);
    }

    private function ours(): bool
    {
        // laravel/pao has a style of its own when an AI runs the command: what was typed tells then.
        return $this->output instanceof MarkedOutputStyle ? $this->output->ours() : str_starts_with((string) ($_SERVER['argv'][1] ?? ''), 'server:');
    }

    /** Later lines line up under the first word, not under the mark. */
    private function marked(string $mark, string $string, int $verbosity): void
    {
        $this->output->writeln("  {$mark} ".str_replace("\n", "\n    ", $string), $verbosity);
    }
}
