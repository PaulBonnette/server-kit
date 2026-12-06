<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Every unit in standards.services is active (running).
 * A name with * matches any installed unit, e.g. 'php*-fpm' for whichever PHP version is installed.
 */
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

        return <<<SH
        for u in {$units}; do
          case "\$u" in
            *'*'*) s=\$(bus systemctl list-units --all --type=service --no-legend --plain "\$u.service" 2>/dev/null | awk '\$3=="active" {a=1} END {if (a) print "active"; else if (NR) print "inactive"}'); echo "\$u=\$s" ;;
            *) echo "\$u=\$(bus systemctl is-active "\$u" 2>/dev/null)" ;;
          esac
        done
        SH;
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

        $units = (array) $server->setting('standards.services', []);
        $result = Result::worst($results, count($results).' running: '.implode(', ', $units));

        return new Result($result->status, $result->message, $details);
    }
}
