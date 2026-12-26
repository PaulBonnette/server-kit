<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

class DiskSpace extends Check
{
    public function name(): string
    {
        return 'disk';
    }

    public function category(): string
    {
        return 'system';
    }

    public function advice(Server $server): ?string
    {
        return "See what takes the room: composer server run --server={$server->name} -- 'sudo du -xh --max-depth=2 / | sort -h | tail -20'  (then delete or move what you don't need)";
    }

    public function command(Server $server): ?string
    {
        $disks = array_map([self::class, 'arg'], (array) $server->setting('standards.resources.disks', ['/']));

        return 'df -P '.implode(' ', $disks).' | tail -n +2';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $max = (int) $server->setting('standards.resources.max_disk_used_percent', 85);
        $results = [];
        $summary = [];

        foreach ($output->lines() as $line) {
            $cols = preg_split('/\s+/', $line);
            if (count($cols) < 6) {
                continue;
            }
            $used = (int) rtrim($cols[4], '%');
            $mount = $cols[5];
            $free = round(((int) $cols[3]) / 1048576, 1);
            $text = "{$mount} {$used}% used ({$free} GB free)";
            $summary[] = $text;
            $results[] = $used > $max ? Result::fail($text) : Result::ok($text);
        }

        if ($results === []) {
            return Result::warn('could not read disk usage', $output->lines());
        }

        return Result::worst($results, implode(', ', $summary));
    }
}
