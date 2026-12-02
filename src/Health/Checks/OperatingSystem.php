<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

class OperatingSystem extends Check
{
    public function name(): string { return 'os'; }

    public function category(): string { return 'system'; }

    public function command(Server $server): ?string
    {
        return '. /etc/os-release; echo "id=$ID"; echo "version=$VERSION_ID"; echo "pretty=$PRETTY_NAME"; echo "arch=$(uname -m)"; echo "kernel=$(uname -r)"';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $os = $output->pairs();
        $label = trim(($os['pretty'] ?? 'unknown').' '.($os['arch'] ?? ''));
        $allowed = (array) $server->setting('standards.os', []);

        if ($allowed === []) {
            return Result::ok($label);
        }

        foreach ($allowed as $want) {
            if (($os['id'] ?? null) === ($want['id'] ?? null) && ($os['version'] ?? null) === (string) ($want['version'] ?? '')) {
                return Result::ok($label);
            }
        }

        $expected = implode(', ', array_map(fn ($w) => "{$w['id']} {$w['version']}", $allowed));

        return Result::warn("{$label} (expected {$expected})");
    }
}
