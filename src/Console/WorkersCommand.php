<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Measure what a PHP worker really takes on a server, to set standards.php.fpm.worker_mb from a number, not a
 * guess. Read-only. Uses each worker's own share of memory (PSS), so memory the workers share is counted once.
 */
class WorkersCommand extends Command
{
    use FirstServer;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:workers
        {server-name? : Shortcut for --server}
        {--server= : Server name}';

    protected $description = 'Measure what a PHP worker takes on a server, and what standards.php.fpm.worker_mb should be';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'workers')) {
            return self::FAILURE;
        }
        if ($server->app !== 'laravel') {
            $this->components->error("{$server->name} is a {$server->type} server: PHP workers are for a Laravel server.");

            return self::FAILURE;
        }

        $out = $this->remote($ssh, $server, self::script(), quiet: true);
        if ($out === null) {
            $this->components->error("Couldn't read the workers on {$server->name}. Check it answers: composer server health --server={$server->name}");

            return self::FAILURE;
        }
        $pairs = self::pairs($out);
        $sizes = [];
        foreach (preg_grep('/^worker=/', preg_split('/\R/', $out) ?: []) as $line) {
            $sizes[] = ((int) substr($line, strpos($line, '|') + 1)) / 1024;
        }
        $ramMb = (int) (($pairs['ram_kb'] ?? 0) / 1024);
        $fpm = Provision::fpmSettings($server);
        $current = $fpm['worker_mb'] ?? 40;
        $share = $fpm['share'] ?? 25;

        foreach ($this->report($server->name, $sizes, $ramMb, $current, $share) as $line) {
            $this->line($line);
        }

        return $sizes === [] ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<float>  $sizes  MB, one per running worker
     * @return list<string>
     */
    public function report(string $name, array $sizes, int $ramMb, int $current, int $share): array
    {
        if ($sizes === []) {
            return ["<fg=red>✗</> {$name}: no PHP-FPM workers are running. Start them: composer server ssh {$name}  (then: sudo systemctl start php-fpm, with the PHP version's name, e.g. php8.3-fpm)"];
        }
        $count = count($sizes);
        $max = (int) ceil(max($sizes));
        $min = (int) floor(min($sizes));
        $avg = (int) round(array_sum($sizes) / $count);
        $suggest = max(10, (int) (ceil($max / 5) * 5));
        $lines = ["{$name}: {$count} PHP ".($count === 1 ? 'worker' : 'workers')." running, using {$min} to {$max} MB each (average {$avg} MB)."];
        if ($count < 3) {
            $lines[] = '  <fg=yellow>!</> Only '.$count.' running, and a worker grows as it serves pages: run this again while the site is busy.';
        }
        $workersAt = fn (int $mb) => max(5, min(200, intdiv($ramMb * $share, 100 * max(1, $mb))));
        if (abs($suggest - $current) <= 5) {
            $lines[] = "  <fg=green>✓</> worker_mb is {$current} MB: it fits.";

            return $lines;
        }
        $lines[] = "  Setup assumes {$current} MB a worker. Use {$suggest} MB, in config/server-kit.php:";
        $lines[] = "    'standards' => ['php' => ['fpm' => ['worker_mb' => {$suggest}]]]";
        if ($ramMb > 0) {
            $lines[] = '  With it this server ('.round($ramMb / 1024, 1).' GB) gets '.$workersAt($suggest).' workers (now '.$workersAt($current)."). Then: composer server setup {$name}";
        }

        return $lines;
    }

    /** Read-only, as the login user: one worker=PID|KB line for each running PHP-FPM worker, and the RAM. */
    public static function script(): string
    {
        return <<<'SH'
        asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }
        for pid in $(ps -eo pid,args | awk '/php-fpm: pool/ && !/awk/ {print $1}'); do
          kb=$(asroot awk '/^Pss:/ {print $2}' "/proc/$pid/smaps_rollup" 2>/dev/null || true)
          [ -n "$kb" ] && echo "worker=$pid|$kb"
        done
        echo "ram_kb=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo)"
        exit 0
        SH;
    }
}
