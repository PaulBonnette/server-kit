<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\AppProcesses;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** Something runs `artisan schedule:run` (cron or systemd) or `schedule:work` is running. */
class Scheduler extends Check
{
    public function name(): string
    {
        return 'scheduler';
    }

    public function category(): string
    {
        return 'laravel';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        $mine = AppProcesses::lines($server);

        return AppProcesses::script($server).<<<SH
        { crontab -l 2>/dev/null; asroot sh -c 'cat /etc/crontab /etc/cron.d/* /var/spool/cron/crontabs/* 2>/dev/null'; } | grep -v '^\s*#' | grep 'schedule:run' | {$mine} | grep -c . | sed 's/^/cron=/'
        for f in \$(grep -rls 'schedule:run' /etc/systemd/system 2>/dev/null); do if {$mine} "\$f" >/dev/null 2>&1; then echo "\$f"; fi; done | head -3 | sed 's/^/unit=/'
        echo "worker=\$(ours '[a]rtisan schedule:work' | grep -c .)"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $units = array_filter($output->lines(), fn ($l) => str_starts_with($l, 'unit='));

        return match (true) {
            (int) ($p['cron'] ?? 0) > 0 => Result::ok('cron runs schedule:run'),
            $units !== [] => Result::ok('systemd runs schedule:run'),
            (int) ($p['worker'] ?? 0) > 0 => Result::ok('schedule:work is running'),
            default => Result::fail('nothing runs the Laravel scheduler (no cron entry, timer or schedule:work)'),
        };
    }
}
