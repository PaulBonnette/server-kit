<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\AppProcesses;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * Do jobs wait too long? A job in a queue that no worker serves waits forever, and nothing else says so; too few workers
 * is a slower way to the same. The app is asked itself, so its own settings count. For queues in the database, Valkey
 * or Redis: the others don't say how long a job has waited. A delayed job counts from when it may run.
 */
class QueueWait extends Check
{
    public function name(): string
    {
        return 'queue-wait';
    }

    public function category(): string
    {
        return 'laravel';
    }

    public function applies(Server $server): bool
    {
        return $server->app === 'laravel' && $server->path !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Why: composer server run --server={$server->name} -- sudo journalctl -n 50  (the app's own log is in storage/logs)";
    }

    public function command(Server $server): ?string
    {
        $path = self::arg((string) $server->path);
        $user = self::arg(Provision::appUser($server));

        return AppProcesses::script($server).<<<SH
        d={$path}; [ -d "\$d/current" ] && d="\$d/current"
        if ! asroot test -r "\$d/.env" || ! asroot test -f "\$d/vendor/autoload.php"; then echo "NO-APP=yes"; exit 0; fi
        echo "workers=\$(ours '[a]rtisan (queue:work|horizon)' | grep -c .)"
        asroot runuser -u {$user} -- sh -c 'umask 007; cd "\$1" && timeout 20 php' _ "\$d" <<'PHP'

        SH.self::PHP."\nPHP";
    }

    private const PHP = <<<'PHP'
        <?php
        error_reporting(0);
        $line = fn (string $key, string $value) => print("\n{$key}=".str_replace(["\r", "\n"], ' ', $value)."\n");
        try {
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $name = (string) config('queue.default');
            $queue = (array) config("queue.connections.{$name}");
            $line('driver', (string) ($queue['driver'] ?? ''));
            $line('default', (string) ($queue['queue'] ?? 'default'));
            if (($queue['driver'] ?? '') === 'database') {
                $rows = Illuminate\Support\Facades\DB::connection($queue['connection'] ?? null)->table($queue['table'] ?? 'jobs')
                    ->whereNull('reserved_at')->where('available_at', '<=', time())
                    ->selectRaw('queue, count(*) as jobs, min(available_at) as since')->groupBy('queue')->get();
                foreach ($rows as $row) {
                    $line('wait', (time() - (int) $row->since).' '.(int) $row->jobs.' '.$row->queue);
                }
            }
            if (($queue['driver'] ?? '') === 'redis') {
                $redis = Illuminate\Support\Facades\Redis::connection($queue['connection'] ?? null);
                $names = [];
                foreach ((array) $redis->keys('queues:*') as $key) {
                    $names[] = preg_replace('/:(delayed|reserved|notify)$/', '', substr($key, strrpos($key, 'queues:') + 7));
                }
                foreach (array_unique($names) as $name) {
                    $since = time();
                    // The oldest are first. One that is tried again says when it was made, not since when it waits.
                    foreach ((array) $redis->lrange("queues:{$name}", 0, 49) as $job) {
                        $job = json_decode($job, true);
                        if (($job['attempts'] ?? 0) == 0) {
                            isset($job['createdAt']) || $line('unknown', 'yes');
                            $since = min($since, ($job['createdAt'] ?? time()) + max(0, (int) ($job['delay'] ?? 0)));
                        }
                    }
                    // A worker moves a delayed job to the others when its time comes: without one it stays here.
                    foreach ((array) $redis->zrangebyscore("queues:{$name}:delayed", '-inf', time(), ['withscores' => true, 'limit' => [0, 1]]) as $due) {
                        $since = min($since, (int) $due);
                    }
                    $jobs = $redis->llen("queues:{$name}") + $redis->zcount("queues:{$name}:delayed", '-inf', time());
                    if ($jobs > 0) {
                        $line('wait', (time() - $since).' '.$jobs.' '.$name);
                    }
                }
            }
            $line('read', 'yes');
        } catch (Throwable $e) {
            $line('error', substr($e->getMessage(), 0, 160));
        }
        PHP;

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }
        $p = $output->pairs();
        if (isset($p['NO-APP'])) {
            return Result::skip('no app deployed yet');
        }
        if (! isset($p['read'])) {
            return Result::warn("the app couldn't be asked which jobs wait".(isset($p['error']) ? ": {$p['error']}" : ''));
        }
        $driver = $p['driver'] ?? '';
        if ($driver === 'sync') {
            return Result::ok('jobs run at once, without a queue');
        }
        if (isset($p['unknown'])) {
            return Result::skip("not checked: this version of Laravel doesn't write down when a job was made");
        }
        if (! in_array($driver, ['database', 'redis'], true)) {
            return Result::skip("not checked: the jobs are in {$driver}, which doesn't say how long they wait");
        }

        $limit = self::seconds((string) ($server->setting('app.queue_max_wait') ?: '10 minutes'));
        $served = Provision::queueNames($server->setting('app.queues')) ?: [$p['default'] ?? 'default'];
        $workers = (int) ($p['workers'] ?? 0);
        $results = [];
        $waiting = 0;
        foreach ($output->lines() as $line) {
            if (preg_match('/^wait=(\d+) (\d+) (.+)$/', $line, $m) !== 1) {
                continue;
            }
            [, $age, $jobs, $queue] = $m;
            $waiting += (int) $jobs;
            if ((int) $age <= $limit) {
                continue;
            }
            $queue = (string) preg_replace('/[^\x20-\x7e]/', '?', $queue);   // a name can hold anything
            $results[] = Result::warn($jobs === '1' ? "{$queue}: 1 job waiting for ".self::time((int) $age) : "{$queue}: {$jobs} jobs waiting, the oldest for ".self::time((int) $age))
                ->withHint(self::hint($server, $queue, $served, $workers));
        }

        return Result::worst($results, $waiting === 0 ? 'no jobs waiting' : "{$waiting} waiting, none for long");
    }

    /** @param  list<string>  $served */
    private static function hint(Server $server, string $queue, array $served, int $workers): string
    {
        $setup = "composer server setup --server={$server->name} --only=app";
        $own = Provision::queueWorkers($server);
        if ($workers === 0 && $own === 0) {
            return "No worker runs: {$setup}  (after adding SERVER_KIT_n_QUEUE_WORKERS=1 to its lines in .env)";
        }
        if ($workers === 0) {
            return "No worker runs: {$setup}";
        }
        if ($own > 0 && ! in_array($queue, $served, true) && ! str_contains(Provision::queueCommand($server), '--queue='.$queue)) {
            return "No worker serves it: {$setup}  (after setting SERVER_KIT_n_QUEUES=".implode(',', [...$served, $queue]).' in its lines in .env)';
        }

        return $own > 0
            ? "Too few workers, or slow jobs: {$setup}  (after setting SERVER_KIT_n_QUEUE_WORKERS=".($own + 1).' in its lines in .env)'
            : "Why: composer server run --server={$server->name} -- ps aux  (do your own workers serve this queue, and are there enough?)";
    }

    private static function time(int $seconds): string
    {
        [$n, $unit] = match (true) {
            $seconds < 120 => [$seconds, 'second'],
            $seconds < 7200 => [intdiv($seconds, 60), 'minute'],
            $seconds < 172800 => [intdiv($seconds, 3600), 'hour'],
            default => [intdiv($seconds, 86400), 'day'],
        };

        return "{$n} {$unit}".($n === 1 ? '' : 's');
    }
}
