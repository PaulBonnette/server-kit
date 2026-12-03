<?php

namespace PaulBonnette\ServerKit\Console;

use InvalidArgumentException;

/**
 * Servers can be named either way:
 *   --server=web-1 --server=web-2   or   --server=web-1,web-2   (named: recommended, clearest in scripts)
 *   web-1 web-2                                                  (positional: a shortcut for typing)
 * Not both in one command.
 */
trait Targets
{
    /** @return list<string> */
    protected function targets(?string $argument = null): array
    {
        $named = [];
        foreach ((array) $this->option('server') as $value) {
            foreach (explode(',', (string) $value) as $part) {
                if (trim($part) !== '') {
                    $named[] = trim($part);
                }
            }
        }

        $positional = $argument === null ? [] : array_values(array_filter(
            (array) ($this->argument($argument) ?? []),
            fn ($v) => $v !== null && $v !== '',
        ));

        if ($named !== [] && $positional !== []) {
            throw new InvalidArgumentException(
                'Name the server either with --server=... or as a plain name, not both (got --server='
                .implode(',', $named).' and '.implode(' ', $positional).').'
            );
        }

        return array_values(array_unique($named ?: $positional));
    }

    /**
     * A repeatable option that also takes comma lists: --check=a --check=b or --check=a,b.
     *
     * @return list<string>
     */
    protected function listOption(string $name): array
    {
        $values = [];
        foreach ((array) $this->option($name) as $value) {
            foreach (explode(',', (string) $value) as $part) {
                if (trim($part) !== '') {
                    $values[] = trim($part);
                }
            }
        }

        return array_values(array_unique($values));
    }

    /** Exactly zero or one server. */
    protected function target(?string $argument = null): ?string
    {
        $targets = $this->targets($argument);
        if (count($targets) > 1) {
            throw new InvalidArgumentException('This command works on one server at a time (got '.implode(', ', $targets).').');
        }

        return $targets[0] ?? null;
    }
}
