<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

class Memory extends Check
{
    public function name(): string
    {
        return 'memory';
    }

    public function category(): string
    {
        return 'system';
    }

    public function advice(Server $server): ?string
    {
        return "See what uses it: composer server run --server={$server->name} -- 'ps aux --sort=-%mem | head'  (if it stays high, the server is too small)";
    }

    public function command(Server $server): ?string
    {
        return "grep -E '^(MemTotal|MemAvailable|SwapTotal|SwapFree):' /proc/meminfo";
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $kb = [];
        foreach ($output->lines() as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
                $kb[$m[1]] = (int) $m[2];
            }
        }
        if (empty($kb['MemTotal']) || ! isset($kb['MemAvailable'])) {
            return Result::warn('could not read /proc/meminfo');
        }

        $used = (int) round(100 * (1 - $kb['MemAvailable'] / $kb['MemTotal']));
        $total = round($kb['MemTotal'] / 1048576, 1);
        $swap = ! empty($kb['SwapTotal'])
            ? ', swap '.(int) round(100 * (1 - ($kb['SwapFree'] ?? 0) / $kb['SwapTotal'])).'% used'
            : ', no swap';
        $text = "{$used}% of {$total} GB used{$swap}";
        $max = (int) $server->setting('standards.resources.max_memory_used_percent', 90);

        return $used > $max ? Result::warn($text) : Result::ok($text);
    }
}
