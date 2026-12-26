<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Stands in for a check class in config/server-kit.php that server-kit doesn't
 * have (any more), such as Checks\Coturn after coturn was removed, so health
 * says so instead of stopping.
 */
class Missing extends Check
{
    public function __construct(private readonly string $class) {}

    public function name(): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', class_basename($this->class)));
    }

    public function category(): string
    {
        return 'system';
    }

    /** Last, under its own heading: a check this server-kit doesn't have. */
    public function group(): string
    {
        return 'other';
    }

    public function advice(Server $server): ?string
    {
        return 'See which checks this server-kit has: composer server config --compare';
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        return Result::warn('no such check in this server-kit: remove '.class_basename($this->class).'::class from config/server-kit.php')
            ->withHint('composer server config --compare');
    }
}
