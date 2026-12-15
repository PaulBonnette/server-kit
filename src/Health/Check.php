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
     * without a way out. A "composer server ..." command here is also what `fix` runs.
     */
    public function advice(Server $server): ?string
    {
        return null;
    }

    /** Shell command to run on the server, or null for a local check. */
    abstract public function command(Server $server): ?string;

    abstract public function evaluate(Server $server, ?Output $output): Result;

    /** false = not relevant for this server (not run, not shown). */
    public function applies(Server $server): bool
    {
        return true;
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
