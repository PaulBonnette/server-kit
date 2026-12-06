<?php

namespace PaulBonnette\ServerKit\Console;

use Symfony\Component\Console\Output\Output;
use Symfony\Component\Console\Output\OutputInterface;

/** Writes to the console as it comes, and keeps the plain text. */
final class TeeOutput extends Output
{
    public string $text = '';

    public function __construct(private readonly OutputInterface $inner)
    {
        parent::__construct($inner->getVerbosity(), false);
    }

    protected function doWrite(string $message, bool $newline): void
    {
        $this->text .= $message.($newline ? "\n" : '');
        $this->inner->write($message, $newline, OutputInterface::OUTPUT_RAW);
    }
}
