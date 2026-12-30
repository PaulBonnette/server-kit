<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Hardening;

/** The small settings setup's base makes (see Hardening), as they are in force now. None of them is a hole by itself: a warning. */
class HardeningCheck extends Check
{
    public function name(): string
    {
        return 'hardening';
    }

    public function category(): string
    {
        return 'security';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name} --only=base --no-upgrade";
    }

    public function command(Server $server): ?string
    {
        return Hardening::read();
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }
        $p = $output->pairs();
        if (! isset($p['x11forwarding'], $p['macs'])) {
            return Result::warn('could not read the settings', array_slice($output->lines(), 0, 3));
        }
        $listed = fn (string $key) => array_map(fn ($l) => substr($l, strlen($key) + 1), array_values(array_filter($output->lines(), fn ($l) => str_starts_with($l, "{$key}="))));
        $time = (int) ($p['logingracetime'] ?? Hardening::LOGIN_TIME);
        $kernel = ['kernel' => [], 'network' => []];
        foreach (Hardening::KERNEL as $path => [$worst, $limit, , $group, $why]) {
            $value = $p[$path] ?? '';   // empty: this kernel doesn't have it
            if ($value !== '' && ($worst === 'min' ? (int) $value < $limit : (int) $value > $limit)) {
                $kernel[$group][] = "{$why} (".basename($path).')';
            }
        }
        // On now, but the firewall's own file switches it off when the server starts (not said twice when it is off already).
        if (isset($p['ufw_martians']) && (int) ($p['net/ipv4/conf/*/log_martians'] ?? 1) > 0) {
            $kernel['network'][] = "traffic from impossible addresses won't be logged after a restart (log_martians in ".Hardening::UFW_FILE.')';
        }
        $missing = array_filter([
            'SSH' => array_filter([
                strtolower($p['x11forwarding']) === 'yes' ? 'graphical forwarding (X11) is on' : null,
                strtolower($p['allowagentforwarding'] ?? '') === 'yes' ? "a login can bring its owner's other keys along (agent forwarding)" : null,
                in_array('0', [$p['clientaliveinterval'] ?? '', $p['clientalivecountmax'] ?? ''], true) ? 'dead connections stay open' : null,
                ($p['sshd_config'] ?? '') === 'open' ? 'others can read /etc/ssh/sshd_config' : null,
                $time === 0 || $time > Hardening::LOGIN_TIME ? 'a login may take '.($time === 0 ? 'forever' : "{$time} seconds") : null,
                array_intersect(Hardening::OLD_MACS, explode(',', strtolower($p['macs']))) !== [] ? 'old checksums are allowed (SHA-1 or 64 bits)' : null,
            ]),
            'network' => array_filter([
                (int) ($p['send_redirects'] ?? 0) !== 0 ? 'it tells others about routes, like a router (send_redirects)' : null,
                (int) ($p['secure_redirects'] ?? 0) !== 0 ? 'it takes routes from its gateways (secure_redirects)' : null,
                ...$kernel['network'],
            ]),
            'kernel' => $kernel['kernel'],
            'crash dumps' => array_filter([
                ($p['core'] ?? '') !== '' && $p['core'] !== Hardening::NO_DUMPS ? 'what a crashed program had in memory can end up in a file' : null,
                (int) ($p['suid_dumpable'] ?? 0) !== 0 ? 'also of programs that run as root (suid_dumpable)' : null,
            ]),
            'kernel modules' => ($open = $listed('module')) === [] ? [] : ['unused ones can be loaded: '.implode(', ', $open)],
            'cron files' => ($open = $listed('cron')) === [] ? [] : ['others can read '.implode(', ', $open)],
            'shared memory' => ($p['shm'] ?? '') === '' || in_array('noexec', explode(',', $p['shm']), true) ? [] : ['programs can be started from shared memory (/dev/shm)'],
        ]);
        if ($missing === []) {
            return Result::ok('SSH, network, kernel, crash dumps, kernel modules, cron files, shared memory');
        }
        $details = [];
        foreach ($missing as $group => $why) {
            $details[] = "{$group}: ".implode('; ', $why);
        }

        $all = array_merge(...array_values($missing));

        return Result::warn('not as safe as it can be: '.(count($all) === 1 ? $all[0] : implode(', ', array_keys($missing))), $details);
    }
}
