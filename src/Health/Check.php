<?php

namespace PaulBonnette\ServerKit\Health;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * A health check. Remote checks return a shell command from command(); the
 * runner sends all of a server's commands in one SSH session and hands each
 * check its own output. Local checks (HTTP, TLS) return null and do their
 * work in evaluate().
 *
 * In commands, `asroot cmd ...` runs cmd as root (directly, or with sudo -n).
 */
abstract class Check
{
    /** Short name shown in reports, e.g. 'firewall'. */
    abstract public function name(): string;

    /** system | patches | security | software | web | laravel | backup | jobs */
    abstract public function category(): string;

    /** The groups health shows checks under, in this order: from the machine up to the website. */
    public const GROUPS = ['system', 'updates', 'access', 'software', 'app', 'website'];

    /** Which of GROUPS health shows this check under (from its category, unless it says otherwise). */
    public function group(): string
    {
        return match ($this->category()) {
            'system' => 'system',
            'patches' => 'updates',
            'security' => 'access',
            'software' => 'software',
            'web' => 'website',
            default => 'app',   // laravel, python, backup, jobs
        };
    }

    /**
     * What to do about a warning or failure that carries no advice of its own, so none is left
     * without a way out.
     */
    public function advice(Server $server): ?string
    {
        return null;
    }

    /** Shell command to run on the server, or null for a local check. */
    abstract public function command(Server $server): ?string;

    abstract public function evaluate(Server $server, ?Output $output): Result;

    /** true: evaluate() itself asks a site, GitHub or git, so it runs next to the others instead of after them. */
    public function asksAround(): bool
    {
        return false;
    }

    /** true: its command takes seconds on the server, so it starts before the others. */
    public function slow(): bool
    {
        return false;
    }

    /** false = not relevant for this server (not run, not shown). */
    public function applies(Server $server): bool
    {
        return true;
    }

    /** The commands for a unit that is down: start it again, and see why it stopped. */
    protected static function restart(Server $server, string $unit, string $label = 'Restart it', string $verb = 'restart'): string
    {
        // systemctl needs the .service of a pattern (php*-fpm), and quotes keep this computer's shell off the *.
        $unit = str_contains($unit, '*') ? escapeshellarg($unit.(str_contains($unit, '.') ? '' : '.service')) : $unit;

        return "{$label}: composer server run --server={$server->name} -- sudo systemctl {$verb} {$unit}\n"
            ."Why: composer server run --server={$server->name} -- sudo journalctl -u {$unit} -n 30";
    }

    protected static function arg(string $value): string
    {
        return escapeshellarg($value);
    }

    /** '26 hours' / '7 days' / 3600 → seconds */
    protected static function seconds(string|int $age): int
    {
        if (is_int($age) || ctype_digit($age)) {
            return (int) $age;
        }
        $ts = strtotime('+'.$age, 0);
        if ($ts === false || $ts <= 0) {
            throw new \InvalidArgumentException("Can't read the duration '{$age}'.");
        }

        return $ts;
    }

    protected static function ago(int $seconds): string
    {
        return match (true) {
            $seconds < 120 => "{$seconds}s ago",
            $seconds < 7200 => intdiv($seconds, 60).'m ago',
            $seconds < 172800 => intdiv($seconds, 3600).'h ago',
            default => intdiv($seconds, 86400).'d ago',
        };
    }
}
