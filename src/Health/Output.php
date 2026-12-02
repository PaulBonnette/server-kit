<?php

namespace PaulBonnette\ServerKit\Health;

/** What one check's command printed on the server, and its exit code. */
final class Output
{
    public function __construct(
        public readonly string $text,
        public readonly int $exitCode = 0,
    ) {}

    public function lines(): array
    {
        return array_values(array_filter(array_map('rtrim', preg_split('/\R/', $this->text)), fn ($l) => $l !== ''));
    }

    public function needsSudo(): bool
    {
        return (bool) preg_match('/sudo: (a password is required|a terminal is required|.*not in the sudoers)/i', $this->text);
    }

    /** key=value lines into an array. */
    public function pairs(): array
    {
        $pairs = [];
        foreach ($this->lines() as $line) {
            if (str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $pairs[trim($k)] = trim($v);
            }
        }

        return $pairs;
    }
}
