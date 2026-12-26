<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

class Load extends Check
{
    public function name(): string
    {
        return 'load';
    }

    public function category(): string
    {
        return 'system';
    }

    public function advice(Server $server): ?string
    {
        return "See what is busy: composer server run --server={$server->name} -- 'ps aux --sort=-%cpu | head'  (if it stays high, the server is too small)";
    }

    public function command(Server $server): ?string
    {
        return 'echo "load=$(cut -d" " -f1-3 /proc/loadavg)"; echo "cpus=$(nproc)"';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $loads = array_map('floatval', explode(' ', $p['load'] ?? '0 0 0'));
        $cpus = max(1, (int) ($p['cpus'] ?? 1));
        $perCpu = ($loads[1] ?? 0) / $cpus;   // 5-minute average
        $text = sprintf('%s (%d CPU%s)', $p['load'] ?? '?', $cpus, $cpus === 1 ? '' : 's');
        $max = (float) $server->setting('standards.resources.max_load_per_cpu', 2.0);

        return $perCpu > $max ? Result::warn("high load {$text}") : Result::ok($text);
    }
}
