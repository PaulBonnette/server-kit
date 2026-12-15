<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** Something runs `artisan schedule:run` (cron or systemd) or `schedule:work` is running. */
class Scheduler extends Check
{
    public function name(): string { return 'scheduler'; }

    public function category(): string { return 'laravel'; }

    public function applies(Server $server): bool
    {
        return (bool) $server->setting('app.scheduler', true);
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        { crontab -l 2>/dev/null; cat /etc/crontab /etc/cron.d/* 2>/dev/null; asroot sh -c 'cat /var/spool/cron/crontabs/* 2>/dev/null'; } | grep -v '^\s*#' | grep -c 'schedule:run' | sed 's/^/cron=/'
        grep -rls 'schedule:run' /etc/systemd/system 2>/dev/null | head -3 | sed 's/^/unit=/'
        echo "worker=$(pgrep -fc 'artisan schedule:work')"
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
