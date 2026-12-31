<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Redis;

/**
 * Valkey, when .env says that this app uses it: it runs, takes the app's own password, answers nobody outside
 * the server, has memory left, and the app really uses it for what .env says.
 */
class RedisServer extends Check
{
    public function name(): string
    {
        return 'redis';
    }

    public function category(): string
    {
        return 'laravel';
    }

    public function applies(Server $server): bool
    {
        return Redis::of($server) !== null && $server->path !== null;
    }

    public function advice(Server $server): ?string
    {
        $unit = Redis::PROGRAMS[Redis::of($server) ?? 'valkey']['unit'];

        return "Why: composer server run --server={$server->name} -- sudo journalctl -u {$unit} -n 30";
    }

    public function command(Server $server): ?string
    {
        $p = Redis::PROGRAMS[Redis::of($server) ?? 'valkey'];
        $path = self::arg((string) $server->path);

        return <<<SH
        asroot bash -s <<'ROOT'
        echo "read=yes"
        if ! command -v {$p['cli']} >/dev/null; then echo "unit=missing"; exit 0; fi
        echo "unit=\$(systemctl is-active {$p['unit']} 2>/dev/null)"
        d={$path}; [ -d "\$d/current" ] && d="\$d/current"
        ss -tlnH 'sport = :6379' 2>/dev/null | awk '{print \$4}' | grep -vE '^(127\\.|\\[::1\\]|\\[::ffff:127\\.)' | head -1 | sed 's/^/outside=/'
        if [ ! -f "\$d/.env" ]; then echo "app=none"; exit 0; fi
        get() { sed -n "s/^\$1=//p" "\$d/.env" | tail -1 | tr -d "\\"'\\r"; }
        c=\$(get CACHE_STORE); [ -n "\$c" ] || c=\$(get CACHE_DRIVER)
        echo "queue=\$(get QUEUE_CONNECTION)"; echo "cache=\$c"; echo "sessions=\$(get SESSION_DRIVER)"
        export REDISCLI_AUTH="\$(get REDIS_PASSWORD)"
        n=\$(get REDIS_DB)
        echo "answer=\$(timeout 5 {$p['cli']} -h 127.0.0.1 -n "\${n:-0}" ping 2>&1 | tail -1 | cut -c1-120)"
        timeout 5 {$p['cli']} -h 127.0.0.1 info 2>/dev/null | tr -d '\\r' | sed -nE 's/^(used_memory|maxmemory|aof_last_write_status|evicted_keys):/\\1=/p; s/^errorstat_OOM:count=/refused=/p'
        ROOT
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }
        $p = $output->pairs();
        $label = Redis::label($server);
        $uses = Redis::uses($server);
        $setup = "Run: composer server redis --server={$server->name} --use=".Redis::of($server).' --for='.implode(',', $uses);
        if (! isset($p['read'])) {
            return Result::warn("could not ask {$label}", array_slice($output->lines(), 0, 3));
        }
        if (($p['unit'] ?? '') !== 'active') {
            return $p['unit'] === 'missing'
                ? Result::fail("{$label} isn't installed, and .env says this site uses it")->withHint($setup)
                : Result::fail("{$label} isn't running: {$this->stops($uses)}")
                    ->withHint("Run: composer server run --server={$server->name} -- sudo systemctl restart ".Redis::PROGRAMS[Redis::of($server) ?? 'valkey']['unit']);
        }
        $results = [];
        if (isset($p['outside'])) {
            $results[] = Result::fail("{$label} listens to others ({$p['outside']}), only the firewall stops them")->withHint("Run: composer server setup --server={$server->name} --only=app");
        }
        if (isset($p['app'])) {
            return Result::worst($results, "{$label} runs, no app deployed yet");
        }
        $not = array_values(array_filter($uses, fn (string $use) => ($p[$use] ?? '') !== 'redis'));
        if ($not === $uses) {
            $results[] = Result::warn("the app doesn't use {$label} yet")->withHint($setup);
        } else {
            if ($not !== []) {
                $results[] = Result::warn("the app doesn't use {$label} for ".Redis::said($not).' yet')->withHint($setup);
            }
            if (($p['answer'] ?? '') !== 'PONG') {
                $results[] = Result::fail("{$label} doesn't let the app in: ".(($p['answer'] ?? '') ?: 'no answer'))->withHint($setup);
            }
        }
        if (($p['aof_last_write_status'] ?? 'ok') !== 'ok') {
            $results[] = Result::fail("{$label} can't write to the disk: jobs would be lost at a restart")->withHint("Is the disk full? composer server health --server={$server->name} --check=disk");
        }
        $used = (int) ($p['used_memory'] ?? 0);
        $max = (int) ($p['maxmemory'] ?? 0);
        $share = $max > 0 ? $used / $max : 0;
        $more = "Give it more: raise redis_memory_share (or redis_max_memory) under 'app' in config/server-kit.php, then: composer server setup --server={$server->name} --only=app";
        if ($share >= 0.9 && (int) ($p['refused'] ?? 0) > 0) {
            $results[] = Result::fail("{$label} is full and refused to take more ({$p['refused']} times)")->withHint($more);
        } elseif ($share >= 0.9) {
            $results[] = Result::warn("{$label} is ".(int) round($share * 100).'% full: what is cached is thrown out early')->withHint($more);
        }

        return Result::worst($results, "{$label}: ".Redis::said($uses).', '.self::mb($used).' of '.self::mb($max).' MB');
    }

    /** @param  list<string>  $uses  what a visitor notices */
    private function stops(array $uses): string
    {
        return array_intersect($uses, ['cache', 'sessions']) === [] ? 'no job is taken or done' : 'the site fails without it';
    }

    private static function mb(int $bytes): int
    {
        return (int) ceil($bytes / 1048576);
    }
}
