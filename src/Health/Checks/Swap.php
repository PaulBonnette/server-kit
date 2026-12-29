<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Swap as SwapFile;

/** What catches a server that runs out of memory: is there swap, will it stay, and is it enough. */
class Swap extends Check
{
    /** A server with less memory than this (GB) needs swap. */
    private const NEEDED_BELOW = 4;

    /** Percent of the last 5 minutes in which programs waited for memory: from here on the server is too small. */
    private const MAX_WAITING = 10;

    /** The same since the last reboot: about 15 minutes a day. Counted from a day on: before that one busy moment weighs too much. */
    private const MAX_WAITED = 1;

    private const MAX_USED = 90;

    public function name(): string
    {
        return 'swap';
    }

    public function category(): string
    {
        return 'system';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name} --only=base --no-upgrade";
    }

    public function command(Server $server): ?string
    {
        return SwapFile::read();
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        if (empty($p['MemTotal'])) {
            return Result::warn('could not read /proc/meminfo');
        }
        if (isset($p['container'])) {
            return Result::skip('a container: its host has the swap');
        }
        try {
            $wanted = SwapFile::wanted($server);
        } catch (\InvalidArgumentException $e) {
            return Result::fail('not a size in config/server-kit.php')->withHint($e->getMessage());
        }

        $fix = (string) $this->advice($server);
        $memory = (int) ceil((int) $p['MemTotal'] / 1048576);
        $total = (int) ($p['SwapTotal'] ?? 0);
        $used = $total === 0 ? 0 : (int) round(100 * (1 - (int) ($p['SwapFree'] ?? 0) / $total));
        $up = (int) ($p['up'] ?? 0);
        $waited = ctype_digit($p['waited'] ?? '') && $up > 0 ? (int) round((int) $p['waited'] / 1_000_000) : null;
        $short = $waited === null ? null : 'short of memory '.self::long($waited).' in '.self::long($up);
        $killed = preg_match('/^(\d+) (.+)$/', $p['killed'] ?? '', $m) === 1 ? $m : null;

        // Most serious first: that one is on the line, the others are in the details.
        $memoryProblems = array_filter([
            $killed !== null ? 'out of memory '.LocalTime::date('M j, H:i', (int) $killed[1]).": {$killed[2]} stopped" : null,
            (float) ($p['waiting'] ?? 0) >= self::MAX_WAITING ? 'short of memory now' : null,
            $waited !== null && $up >= 86400 && 100 * $waited / $up >= self::MAX_WAITED ? $short : null,
            $used >= self::MAX_USED ? 'almost full' : null,
        ]);
        $fileProblems = array_filter([
            isset($p['readable']) ? "others can read {$p['readable']}" : null,
            isset($p['temporary']) ? "{$p['temporary']} is gone after a reboot" : null,
        ]);
        $hints = array_filter([
            $memoryProblems === [] ? null : "Run: composer server run --server={$server->name} -- 'ps aux --sort=-%mem | head'  (if it keeps happening: more memory)",
            $fileProblems === [] ? null : $fix,
        ]);
        $problems = [...array_values($memoryProblems), ...array_values($fileProblems)];
        $size = round($total / 1048576, 1)." GB, {$used}% used";

        if ($total === 0) {
            $size = 'none';
            $fine = $wanted === 0 ? "none, 'swap' is false in config/server-kit.php" : "none, not needed ({$memory} GB of memory)";
            if ($wanted !== 0 && ($wanted !== null || $memory < self::NEEDED_BELOW)) {
                $problems[] = 'Linux may stop the database if memory runs out';
                $hints[] = match (true) {
                    // On a Pi the swap in memory (zram) comes with the application part.
                    isset($p['pi']) => "Run: composer server setup --server={$server->name} --only=app",
                    $wanted === null && (int) ($p['free'] ?? 0) < 10 * SwapFile::MIN_MB => $fix.'  (first free disk space, up to '.(10 * SwapFile::MIN_MB / 1024).' GB)',
                    default => $fix,
                };
            }
        } else {
            $fine = "{$size}. Healthy ".($up > 0 && $up < 86400 ? 'so far' : 'usage');
        }

        if ($problems === []) {
            $seen = implode(', ', array_filter([$short, 'nothing stopped in 7 days']));

            return Result::ok($fine, [$seen]);
        }

        return Result::warn("{$size}. ".ucfirst($problems[0]), array_slice($problems, 1))->withHint(implode("\n", $hints));
    }

    /** 4 s, 12 minutes, 3 hours, 12 days: the largest unit there are at least two of. */
    private static function long(int $seconds): string
    {
        foreach (['days' => 86400, 'hours' => 3600, 'minutes' => 60] as $unit => $size) {
            if ($seconds >= 2 * $size) {
                return intdiv($seconds, $size)." {$unit}";
            }
        }

        return "{$seconds} s";
    }
}
