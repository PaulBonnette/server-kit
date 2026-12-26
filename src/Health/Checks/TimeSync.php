<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

class TimeSync extends Check
{
    public function name(): string
    {
        return 'time';
    }

    public function category(): string
    {
        return 'system';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return 'echo "synced=$(bus timedatectl show -p NTPSynchronized --value 2>/dev/null)"; echo "tz=$(bus timedatectl show -p Timezone --value 2>/dev/null)"';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $tz = $p['tz'] ?? '';

        return match ($p['synced'] ?? '') {
            'yes' => Result::ok(trim("clock synced {$tz}")),
            'no' => Result::fail('clock is not synced (NTP)'),
            default => Result::warn('could not read time sync status'),
        };
    }
}
