<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * PHP-FPM under load, for each running PHP version. Visitors wait when every worker is busy, and the only trace is a
 * log line, so this reads the last 24 hours of it: how often it ran out of workers (pm.max_children), how many requests
 * were stopped for taking too long, and how often a worker crashed. It also sets the number of workers against the
 * memory they use: more workers than the RAM holds sends the server into swap, or has the kernel kill them.
 * Ubuntu's own setting is 5 workers, which a busy site outgrows long before the server does: setup sizes them from the RAM.
 */
class PhpFpm extends Check
{
    /** How much of the RAM the workers may use at most: the rest is for the database, the web server and the system. */
    private const MEMORY_SHARE = 0.7;

    /** Idle workers are small; a Laravel request under load needs at least this much, so sizing never assumes less. */
    private const MIN_WORKER_KB = 40960;

    public function name(): string { return 'php-fpm'; }

    public function category(): string { return 'software'; }

    public function applies(Server $server): bool
    {
        return $server->app === 'laravel';
    }

    public function advice(Server $server): ?string
    {
        return "Why: composer server run --server={$server->name} -- 'sudo journalctl -u \"php*-fpm\" --since -24h | tail -30'";
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        units=$(bus systemctl list-units --type=service --no-legend --plain --state=active 'php*-fpm.service' | awk '{print $1}')
        if [ -z "$units" ]; then echo "units=0"; exit 0; fi
        echo "units=1"
        echo "mem_kb=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo)"
        for u in $units; do
          v=${u#php}; v=${v%-fpm.service}; k=$(printf '%s' "$v" | tr -c 'A-Za-z0-9\n' _)
          echo "version=$v"
          conf=$(asroot cat /etc/php/$v/fpm/pool.d/*.conf 2>/dev/null | grep -vE '^[[:space:]]*;')
          echo "max_$k=$(printf '%s\n' "$conf" | sed -nE 's/^[[:space:]]*pm\.max_children[[:space:]]*=[[:space:]]*([0-9]+).*/\1/p' | tail -1)"
          echo "pm_$k=$(printf '%s\n' "$conf" | sed -nE 's/^[[:space:]]*pm[[:space:]]*=[[:space:]]*([a-z]+).*/\1/p' | tail -1)"
          mp=$(bus systemctl show -p MainPID --value "$u")
          if [ -n "$mp" ] && [ "$mp" != 0 ]; then
            echo "workers_$k=$(pgrep -c -P "$mp" || true)"
            echo "rss_kb_$k=$(ps -o rss= --ppid "$mp" 2>/dev/null | awk '{s += $1; n++} END {if (n) printf "%d", s / n; else print 0}')"
          fi
          log=$(asroot journalctl -u "$u" --since '-24h' --no-pager -o cat 2>&1 || true)
          printf '%s\n' "$log" | grep -m1 '^sudo:' || true
          echo "reached_$k=$(printf '%s\n' "$log" | grep -c 'reached pm.max_children' || true)"
          echo "timed_$k=$(printf '%s\n' "$log" | grep -cE 'execution timed out|executing too slow' || true)"
          echo "crashed_$k=$(printf '%s\n' "$log" | grep -c 'exited on signal' || true)"
        done
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        if (($p['units'] ?? '1') === '0') {
            return Result::fail('no PHP-FPM is running, so PHP pages are not served')
                ->withHint("Run: composer server setup --server={$server->name}");
        }
        if ($output->needsSudo()) {
            return Result::skip("can't read PHP-FPM's log without sudo");
        }

        $memKb = (int) ($p['mem_kb'] ?? 0);
        $versions = array_values(array_filter($output->lines(), fn ($l) => str_starts_with($l, 'version=')));
        $results = [];
        $ok = [];
        foreach ($versions as $line) {
            $v = substr($line, strlen('version='));
            $k = preg_replace('/[^A-Za-z0-9]/', '_', $v);
            $max = (int) ($p["max_{$k}"] ?? 0);
            $workers = (int) ($p["workers_{$k}"] ?? 0);
            $rssKb = (int) ($p["rss_kb_{$k}"] ?? 0);
            $reached = (int) ($p["reached_{$k}"] ?? 0);
            $timed = (int) ($p["timed_{$k}"] ?? 0);
            $crashed = (int) ($p["crashed_{$k}"] ?? 0);
            // Setup writes the pool from the RAM, so a hand edit of the pool file would be undone by it: say where to change it.
            $edit = "Setup sizes the workers from the RAM (standards.php.fpm in config/server-kit.php): run composer server setup {$server->name}, or give it a number: 'fpm' => ['max_children' => N]";
            $mb = $rssKb > 0 ? (int) round($rssKb / 1024) : null;
            $sizeKb = max($rssKb, self::MIN_WORKER_KB);
            $sizeMb = (int) round($sizeKb / 1024);
            $fits = $memKb > 0 ? (int) floor(self::MEMORY_SHARE * $memKb / $sizeKb) : null;

            if ($reached > 0) {
                $why = $max > 0 ? " (pm.max_children is {$max})" : '';
                $hint = match (true) {
                    $fits !== null && $fits > $max => "PHP-FPM ran out of workers and visitors waited. Memory has room: about {$fits} workers of ~{$sizeMb} MB fit. {$edit}",
                    $fits !== null => "PHP-FPM ran out of workers and visitors waited, but memory is the limit: a busy worker takes ~{$sizeMb} MB, and about {$fits} fit. Make the slowest pages faster, add RAM, or spread the site over another server.",
                    default => "PHP-FPM ran out of workers and visitors waited. {$edit}",
                };
                $results[] = ($reached >= 20 ? Result::fail(...) : Result::warn(...))(
                    "PHP {$v} ran out of workers {$reached} time".($reached === 1 ? '' : 's')." in the last 24h{$why}: visitors waited"
                )->withHint($hint);
            }
            if ($max > 0 && $memKb > 0 && $max * $sizeKb > self::MEMORY_SHARE * $memKb) {
                $need = (int) round($max * $sizeKb / 1024);
                $have = (int) round($memKb / 1024);
                $results[] = Result::warn("PHP {$v}: if all {$max} workers get busy they use about {$need} MB of this server's {$have} MB, and it would swap or the kernel would kill processes")
                    ->withHint(($fits !== null ? "Lower pm.max_children to about {$fits}. " : '').$edit);
            }
            if ($timed > 0) {
                $results[] = Result::warn("PHP {$v}: {$timed} request".($timed === 1 ? ' was' : 's were').' stopped for taking too long (or logged as slow) in the last 24h')
                    ->withHint("Which ones: composer server run --server={$server->name} -- 'sudo journalctl -u php{$v}-fpm --since -24h | grep -E \"timed out|too slow\" | tail'");
            }
            if ($crashed > 0) {
                $results[] = ($crashed >= 3 ? Result::fail(...) : Result::warn(...))(
                    "PHP {$v}: a worker crashed {$crashed} time".($crashed === 1 ? '' : 's').' in the last 24h (usually an extension or a memory limit)'
                )->withHint("See it: composer server run --server={$server->name} -- 'sudo journalctl -u php{$v}-fpm --since -24h | grep \"exited on signal\" | tail'");
            }
            $ok[] = "PHP {$v}: ".($workers > 0 ? "{$workers} of " : '').($max > 0 ? "{$max} workers" : 'workers').($mb !== null ? ", ~{$mb} MB each" : '').', never ran out in 24h';
        }

        return Result::worst($results, implode('; ', $ok));
    }
}
