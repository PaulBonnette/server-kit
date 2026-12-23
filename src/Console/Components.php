<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\View\Components\Factory;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Laravel's console components with one change: a failure is a red ✗ and the message, never an "ERROR" badge.
 * Every `$this->components->error(...)` in the package comes through here, so the message itself says what to run.
 */
class Components extends Factory
{
    public function error(string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL): void
    {
        // Later lines line up under the first word, not under the mark.
        $this->output->writeln('  <fg=red;options=bold>✗</> '.str_replace("\n", "\n    ", $string), $verbosity);
    }
}
