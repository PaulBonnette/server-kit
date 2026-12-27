<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;

class RebootRequired extends Check
{
    public function name(): string
    {
        return 'reboot';
    }

    public function category(): string
    {
        return 'patches';
    }

    public function advice(Server $server): ?string
    {
        return "Reboot (the site is down for a minute or two): composer server run --server={$server->name} -- sudo reboot";
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        echo "now=$(date +%s)"
        echo "uptime=$(cut -d. -f1 /proc/uptime)"
        if [ -f /var/run/reboot-required ]; then echo "since=$(stat -c %Y /var/run/reboot-required)"; fi
        if [ -f /var/run/reboot-required.pkgs ]; then sed 's/^/pkg=/' /var/run/reboot-required.pkgs | sort -u | head -10; fi
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $up = 'up '.self::ago((int) ($p['uptime'] ?? 0));
        $up = str_replace(' ago', '', $up);

        if (! isset($p['since'])) {
            return Result::ok("not needed ({$up})");
        }

        $waiting = (int) $p['now'] - (int) $p['since'];
        $details = array_values(array_map(fn ($l) => substr($l, 4), array_filter($output->lines(), fn ($l) => str_starts_with($l, 'pkg='))));
        $limit = self::seconds($server->setting('standards.updates.max_reboot_pending', '7 days'));
        $message = 'reboot required since '.LocalTime::date('Y-m-d', (int) $p['since']);
        $hint = "Reboot (the site is down for a minute or two): composer server run {$server->name} -- sudo reboot";

        return ($waiting > $limit ? Result::fail($message, $details) : Result::warn($message, $details))->withHint($hint);
    }
}
