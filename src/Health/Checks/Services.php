<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** Every unit in standards.services is active (running). */
class Services extends Check
{
    public function name(): string { return 'services'; }

    public function category(): string { return 'software'; }

    public function applies(Server $server): bool
    {
        return (array) $server->setting('standards.services', []) !== [];
    }

    public function command(Server $server): ?string
    {
        $units = implode(' ', array_map([self::class, 'arg'], (array) $server->setting('standards.services', [])));

        return "for u in {$units}; do echo \"\$u=\$(systemctl is-active \"\$u\" 2>/dev/null)\"; done";
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $states = $output->pairs();
        $results = [];
        $details = [];

        foreach ((array) $server->setting('standards.services', []) as $unit) {
            $state = ($states[$unit] ?? '') ?: 'not found';
            $details[] = ($state === 'active' ? '✓ ' : '✗ ')."{$unit}: {$state}";
            $results[] = $state === 'active' ? Result::ok() : Result::fail("{$unit} is {$state}");
        }

        $result = Result::worst($results, count($results).' running');

        return new Result($result->status, $result->message, $details);
    }
}
