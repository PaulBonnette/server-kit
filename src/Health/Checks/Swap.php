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
        $look = "See what uses the memory: composer server run --server={$server->name} -- 'ps aux --sort=-%mem | head'  (if this goes on, the server needs more memory, not more swap)";
        $memory = (int) ceil((int) $p['MemTotal'] / 1048576);
        $total = (int) ($p['SwapTotal'] ?? 0);
        $used = $total === 0 ? 0 : (int) round(100 * (1 - (int) ($p['SwapFree'] ?? 0) / $total));
        $results = [];
        $ok = round($total / 1048576, 1)." GB, {$used}% used";

        if ($total === 0) {
            $none = 'none: if memory runs out, Linux stops a program, often the database';
            $ok = $wanted === 0 ? "none, as 'swap' => false in config/server-kit.php says" : "none, not needed with {$memory} GB of memory";
            $results[] = match (true) {
                $wanted === 0, $wanted === null && $memory >= self::NEEDED_BELOW => Result::ok(),
                // On a Pi the swap in memory (zram) comes with the application part.
                isset($p['pi']) => Result::warn($none)->withHint("Run: composer server setup --server={$server->name} --only=app"),
                $wanted === null && (int) ($p['free'] ?? 0) < 10 * SwapFile::MIN_MB => Result::warn($none)
                    ->withHint('Free disk space first, until '.(10 * SwapFile::MIN_MB / 1024)." GB is free. Then: composer server setup --server={$server->name} --only=base --no-upgrade"),
                default => Result::warn($none)->withHint($fix),
            };
        }
        foreach (['readable' => 'others can read %s: passwords from memory can be in it', 'temporary' => "%s won't be back after a reboot"] as $key => $text) {
            if (isset($p[$key])) {
                $results[] = Result::warn(sprintf($text, $p[$key]))->withHint($fix);
            }
        }
        if ($used >= self::MAX_USED) {
            $results[] = Result::warn("{$used}% used: almost nothing left to catch a peak")->withHint($look);
        }
        if ((float) ($p['waiting'] ?? 0) >= self::MAX_WAITING) {
            $results[] = Result::warn('short of memory now: programs waited for it '.(int) round((float) $p['waiting']).'% of the last 5 minutes')->withHint($look);
        }
        if (preg_match('/^(\d+) (.+)$/', $p['killed'] ?? '', $m) === 1) {
            $results[] = Result::warn("memory ran out: Linux stopped {$m[2]} on ".LocalTime::date('M j, H:i', (int) $m[1]))->withHint($look);
        }

        return Result::worst($results, $ok);
    }
}
