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

    /** Names in a type's services that only open a port and have no systemd unit of their own. */
    public const PORT_ONLY = ['http', 'vault'];

    /** @return list<string> the units to check */
    public static function units(Server $server): array
    {
        return array_values(array_diff((array) $server->setting('standards.services', []), self::PORT_ONLY));
    }

    public function applies(Server $server): bool
    {
        return self::units($server) !== [];
    }

    public function advice(Server $server): ?string
    {
        return "Why: composer server run --server={$server->name} -- sudo journalctl -u <the service named above> -n 30";
    }

    public function command(Server $server): ?string
    {
        $units = implode(' ', array_map([self::class, 'arg'], self::units($server)));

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

        foreach (self::units($server) as $unit) {
            $state = ($states[$unit] ?? '') ?: 'not found';
            $details[] = ($state === 'active' ? '✓ ' : '✗ ')."{$unit}: {$state}";
            $results[] = $state === 'active' ? Result::ok() : ($state === 'not found'
                ? Result::fail("{$unit} is {$state}")->withHint("Run: composer server setup --server={$server->name}")
                : Result::fail("{$unit} is {$state}")->withHint("Restart it: composer server fix --server={$server->name} --check=services")->withRestart([$unit => 'restart']));
        }

        $units = self::units($server);
        $result = Result::worst($results, count($results).' running: '.implode(', ', $units));

        return new Result($result->status, $result->message, $details, $result->hint, restart: $result->restart);
    }
}
