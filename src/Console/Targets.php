<?php

namespace PaulBonnette\ServerKit\Console;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;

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

    /** The one server named, the only one there is, or the one picked from a list. */
    protected function oneServer(ServerRepository $servers, ?string $argument = null): ?Server
    {
        $name = $this->target($argument);
        $all = $servers->all();
        if ($name === null) {
            if ($all === []) {
                $this->components->error('No servers yet: composer server add');

                return null;
            }
            if (count($all) > 1 && ! $this->input->isInteractive()) {
                $this->components->error('Which server? Add --server=NAME.');

                return null;
            }
            $name = count($all) === 1 ? self::onlyServer($this, $all) : $this->choice('Which server?', array_keys($all));
        }

        return $servers->find((string) $name);
    }

    /**
     * A planned type that setup and deploy don't handle yet: say so and stop, rather
     * than half set up a server. health still works on it: checks only read.
     */
    protected function unsupported(Server $server, string $command): bool
    {
        if ($server->supported) {
            return false;
        }
        $ready = array_keys(array_filter((array) config('server-kit.types', []), fn ($t) => is_array($t) && ($t['supported'] ?? true)));
        $this->components->error("{$server->name} is a {$server->type} server, and server-kit doesn't support {$server->type} yet: {$command} works on "
            .implode(', ', $ready).'. health still checks it.');

        return true;
    }

    /** The one server there is, said so (no --server needed while there's only one). */
    protected static function onlyServer(\Illuminate\Console\Command $command, array $all): string
    {
        $name = (string) array_key_first($all);
        $command->line("<fg=gray>Using {$name}, the only server in .env (SERVER_KIT_n_ALIAS).</>");

        return $name;
    }
}
