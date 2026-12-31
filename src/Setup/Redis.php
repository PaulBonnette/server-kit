<?php

namespace PaulBonnette\ServerKit\Setup;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Health\AppProcesses;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Valkey for a Laravel app's queues, cache and sessions (SERVER_KIT_n_REDIS and SERVER_KIT_n_REDIS_FOR).
 * Without them the app keeps using its database. One program serves every site on a server: it answers on the server
 * itself only, with a password, and each site has two numbered databases of its own (one for the cache, because
 * cache:clear empties all of it).
 *
 * It took over from Redis as it was before 2024, and to Laravel it is redis: so are the names here. Redis itself isn't
 * offered: Ubuntu's own team looks after Valkey only, and Redis's makers had their build systems broken into in December 2026.
 */
final class Redis
{
    /** What each takes. (One for now.) */
    public const PROGRAMS = [
        'valkey' => ['name' => 'Valkey', 'package' => 'valkey-server', 'unit' => 'valkey-server', 'conf' => '/etc/valkey/valkey.conf', 'group' => 'valkey', 'cli' => 'valkey-cli'],
    ];

    /** What it can handle, and how it is said. */
    public const USES = ['queue' => 'queues', 'cache' => 'cache', 'sessions' => 'sessions'];

    /** On the server, root only: which numbered databases each app has, and what it used before. */
    public const STATE = '/etc/server-kit/redis';

    /** valkey, or null: the app's database. */
    public static function of(Server $server): ?string
    {
        $program = (string) $server->setting('app.redis', '');

        return $server->app === 'laravel' && isset(self::PROGRAMS[$program]) ? $program : null;
    }

    /** The name people know. */
    public static function label(Server $server): string
    {
        return self::PROGRAMS[self::of($server) ?? 'valkey']['name'];
    }

    /** @return list<string> queue, cache, sessions: what it handles for this app */
    public static function uses(Server $server): array
    {
        return self::of($server) === null ? [] : self::parseUses((string) $server->setting('app.redis_for', 'queue,cache'));
    }

    /** @return list<string> in the order of USES; throws on a word that isn't one */
    public static function parseUses(string $value): array
    {
        $words = preg_split('/[\s,]+/', strtolower($value), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_map(fn (string $word) => ['queues' => 'queue', 'session' => 'sessions'][$word] ?? $word, $words);
        if ($words === [] || ($wrong = array_diff($words, array_keys(self::USES))) !== []) {
            throw new InvalidArgumentException("'".implode(', ', $wrong ?? [])."' isn't something it can handle: use ".implode(', ', array_keys(self::USES)).', one or more, with commas.');
        }

        return array_values(array_intersect(array_keys(self::USES), $words));
    }

    /** @param  list<string>  $uses  "queues and cache" */
    public static function said(array $uses): string
    {
        $words = array_map(fn (string $use) => self::USES[$use], $uses);
        $last = (string) array_pop($words);

        return $words === [] ? $last : implode(', ', $words)." and {$last}";
    }

    /** For setup's plan, or null. */
    public static function summary(Server $server): ?string
    {
        return self::of($server) === null ? null
            : self::label($server).' for '.self::said(self::uses($server)).', reachable from this server only: deploy switches the app to it';
    }

    /** Install it, or put its settings right; '' when the app uses its database. Runs after Provision's prelude. */
    public static function install(Server $server): string
    {
        $program = self::of($server);
        if ($program === null) {
            return '';
        }
        $p = self::PROGRAMS[$program];
        $share = max(1, min(80, (int) $server->setting('app.redis_memory_share', 10)));
        $fixed = max(0, (int) $server->setting('app.redis_max_memory', 0));
        $state = self::STATE;
        $path = escapeshellarg((string) $server->path);

        return <<<SH
        # Redis answers on the same port. A Redis or Valkey that server-kit didn't set up is left alone when it holds something.
        if [ "\$(dpkg-query -W -f='\${db:Status-Status}' redis-server 2>/dev/null)" = installed ]; then
          echo "error=Redis is on this server already, and it uses the same port: nothing was changed. If nothing needs it, remove it (sudo apt-get remove redis-server), then run this again"
          exit 1
        fi
        kit="\$(dirname {$p['conf']})/server-kit.conf"
        if ! asroot test -f "\$kit"; then
          if systemctl is-active -q {$p['unit']} 2>/dev/null; then
            keys=\$({$p['cli']} -h 127.0.0.1 dbsize 2>/dev/null | tr -dc 0-9)
            if [ "\$keys" != 0 ]; then echo "error={$p['name']} runs on this server already, server-kit didn't set it up, and it holds something or has a password: nothing was changed. If you don't need it, remove it (sudo apt-get purge {$p['package']}), then run this again"; exit 1; fi
          elif asroot ss -tlnH 'sport = :6379' 2>/dev/null | grep -q .; then
            echo "error=another program uses port 6379, which {$p['name']} needs: nothing was changed. See which: sudo ss -tlnp 'sport = :6379'"; exit 1
          fi
        fi
        apt_get install --no-install-recommends {$p['package']} >/dev/null

        pass=\$(asroot sed -n 's/^requirepass //p' "\$kit" 2>/dev/null || true)
        [ -n "\$pass" ] || pass=\$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \\n')
        mb={$fixed}
        if [ "\$mb" = 0 ]; then mb=\$(awk '/^MemTotal/ {m = int(\$2 / 1024 * {$share} / 100); print (m < 64 ? 64 : m)}' /proc/meminfo); fi
        new=\$(mktemp)
        cat > "\$new" <<CONF
        # Written by server-kit (setup): changes here are replaced. Read after everything in the main file.
        bind 127.0.0.1 -::1
        port 6379
        protected-mode yes
        requirepass \$pass
        # Two for each site.
        databases 64
        # Full: cached items and sessions that would end anyway go first. Jobs have no end, so none is ever dropped.
        maxmemory \${mb}mb
        maxmemory-policy volatile-lru
        # Every change is on the disk within a second, so jobs are still there after a restart.
        appendonly yes
        appendfsync everysec
        save ""
        CONF
        if ! asroot cmp -s "\$new" "\$kit"; then
          asroot install -m 640 -o root -g {$p['group']} "\$new" "\$kit"
          restart=yes
        fi
        rm -f "\$new"
        if ! asroot grep -qxF "include \$kit" {$p['conf']}; then printf '\\n# server-kit\\ninclude %s\\n' "\$kit" | asroot tee -a {$p['conf']} >/dev/null; restart=yes; fi
        asroot systemctl enable -q {$p['unit']} 2>/dev/null || true
        if [ "\${restart:-no}" = yes ]; then asroot systemctl restart {$p['unit']} || true; else asroot systemctl start {$p['unit']} || true; fi
        pong=
        for i in 1 2 3 4 5 6 7 8 9 10; do pong=\$(REDISCLI_AUTH="\$pass" {$p['cli']} -h 127.0.0.1 ping 2>/dev/null || true); [ "\$pong" = PONG ] && break; sleep 1; done
        if [ "\$pong" != PONG ]; then echo "error={$p['name']} did not start. See why: sudo journalctl -u {$p['unit']} -n 30"; exit 1; fi

        # This app's two databases: a number it keeps, whatever the site is called.
        asroot install -d -m 755 /etc/server-kit
        asroot install -d -m 700 {$state}
        asroot touch {$state}/sites
        app={$path}
        if ! asroot grep -qE "^[0-9]+ \$app\$" {$state}/sites; then
          n=0; while asroot grep -qE "^\$n " {$state}/sites; do n=\$((n + 1)); done
          if [ "\$n" -gt 31 ]; then echo "error=32 sites on this server use {$p['name']} already, and there is no room for one more"; exit 1; fi
          echo "\$n \$app" | asroot tee -a {$state}/sites >/dev/null
        fi
        echo "step={$p['name']} \$({$p['cli']} --version | grep -oE '[0-9]+\\.[0-9]+\\.[0-9]+' | head -1): up to \$mb MB of memory, reachable from this server only, with a password"
        SH;
    }

    /** What the server and its app use now: env=yes|no, queue=, cache=, sessions=, ours=yes|no (server-kit gave it its databases). */
    public static function current(Server $server): string
    {
        $path = escapeshellarg((string) $server->path);
        $state = self::STATE;

        return Provision::prelude().<<<SH
        app={$path}; d="\$app"; [ -d "\$d/current" ] && d="\$d/current"
        if asroot test -f "\$d/.env" && asroot test -f "\$d/vendor/autoload.php"; then echo env=yes; else echo env=no; exit 0; fi
        get() { asroot sed -n "s/^\$1=//p" "\$d/.env" | tail -1 | tr -d "\\"'\\r"; }
        c=\$(get CACHE_STORE); [ -n "\$c" ] || c=\$(get CACHE_DRIVER)
        echo "queue=\$(get QUEUE_CONNECTION)"; echo "cache=\$c"; echo "sessions=\$(get SESSION_DRIVER)"
        if asroot grep -qsE "^[0-9]+ \$app\$" {$state}/sites; then echo ours=yes; else echo ours=no; fi
        SH;
    }

    /**
     * Make the app use it for $uses, and what it used before for the rest. In this order: nothing changes while jobs wait
     * in the queue it leaves; the app is started with the new settings and must read and write with them; then its .env
     * changes, the site and the workers pick it up, and a job that arrived meanwhile is done from the old queue.
     * Says state=not-deployed, already or switched. After "switched" call done() or undo().
     *
     * @param  list<string>  $uses  none: back to what it used before
     */
    public static function switch(Server $server, array $uses): string
    {
        $path = escapeshellarg((string) $server->path);
        $user = escapeshellarg(Provision::appUser($server));
        $yes = fn (string $use) => in_array($use, $uses, true) ? 'yes' : '';
        $conf = escapeshellarg(dirname(self::PROGRAMS[self::of($server) ?? 'valkey']['conf']).'/server-kit.conf');
        $state = self::STATE;
        $name = $server->name;
        $on = $uses === [] ? '' : 'yes';
        $php = self::PHP;
        $workers = AppProcesses::script($server);
        $env = self::env();

        return Provision::prelude().<<<SH
        asroot bash -s <<'ROOT'
        set -e
        app={$path}; user={$user}; state={$state}
        asroot() { "\$@"; }
        d="\$app"; [ -d "\$d/current" ] && d="\$d/current"
        f="\$d/.env"
        if [ ! -f "\$f" ] || [ ! -f "\$d/vendor/autoload.php" ]; then echo "state=not-deployed"; exit 0; fi
        id=\$(printf %s "\$app" | md5sum | cut -c1-12)
        {$workers}
        {$env}
        cachekey=CACHE_STORE
        if [ -f "\$d/config/cache.php" ] && ! grep -q CACHE_STORE "\$d/config/cache.php" && grep -q CACHE_DRIVER "\$d/config/cache.php"; then cachekey=CACHE_DRIVER; fi
        want() {   # KEY yes|'': redis, or what the app used before, or what it has
          now=\$(get "\$1")
          if [ -n "\$2" ]; then echo redis
          elif [ "\$now" = redis ]; then b=\$(sed -n "s/^\$1=//p" "\$state/\$id.before" 2>/dev/null | tail -1); echo "\${b:-database}"
          else echo "\$now"; fi
        }
        q=\$(want QUEUE_CONNECTION '{$yes('queue')}'); c=\$(want "\$cachekey" '{$yes('cache')}'); s=\$(want SESSION_DRIVER '{$yes('sessions')}')
        names=(QUEUE_CONNECTION "\$cachekey" SESSION_DRIVER); values=("\$q" "\$c" "\$s")
        if [ -n '{$on}' ]; then
          url=\$(get REDIS_URL); host=\$(get REDIS_HOST)
          case "\${url:-null}/\${host:-localhost}" in
            null/127.0.0.1|null/localhost|null/null) ;;
            *) echo "error=this app's .env already names a Redis somewhere else (REDIS_HOST or REDIS_URL), so it was left alone. To use the one on this server, take that line out: composer server env {$name}"; exit 1 ;;
          esac
          n=\$(sed -n "s|^\\([0-9]*\\) \$app\\\$|\\1|p" "\$state/sites" 2>/dev/null | head -1)
          pass=\$(sed -n 's/^requirepass //p' {$conf} 2>/dev/null)
          if [ -z "\$n" ] || [ -z "\$pass" ]; then echo "error=it isn't set up on this server yet. Run: composer server setup --server={$name} --only=app"; exit 1; fi
          names+=(REDIS_HOST REDIS_PORT REDIS_PASSWORD REDIS_DB REDIS_CACHE_DB); values+=(127.0.0.1 6379 "\$pass" "\$((n * 2))" "\$((n * 2 + 1))")
          if [ -n "\$(get REDIS_USERNAME)" ]; then names+=(REDIS_USERNAME); values+=(null); fi
        fi
        same=yes
        for i in "\${!names[@]}"; do if [ "\$(get "\${names[\$i]}")" != "\${values[\$i]}" ]; then same=no; fi; done
        if [ "\$same" = yes ]; then echo "state=already"; exit 0; fi

        laravel() {   # what to do: a small program that starts the app as its own user
          SK_DO="\$1" SK_QUEUE="\${2:-}" runuser -u "\$user" -- sh -c 'umask 007; cd "\$1" && timeout 40 php' _ "\$d" <<'PHP'
        {$php}
        PHP
        }
        value() { printf '%s\\n' "\$1" | sed -n "s/^\$2=//p" | tail -1; }

        # 1. Jobs in the queue it leaves would never be done: wait a little for them, and stop when they stay.
        old=
        if [ "\$(get QUEUE_CONNECTION)" != "\$q" ]; then
          for i in 1 2 3 4 5 6 7 8 9 10; do
            out=\$(laravel ask 2>&1) || true
            if [ "\$(value "\$out" read)" != yes ]; then echo "error=the app couldn't say which jobs wait (\$(value "\$out" error)), so nothing was changed"; exit 1; fi
            ready=\$(value "\$out" ready); later=\$(value "\$out" later); old=\$(value "\$out" name)
            if [ "\$ready" = 0 ] || [ "\$later" != 0 ]; then break; fi
            sleep 3
          done
          if [ "\$ready" != 0 ] || [ "\$later" != 0 ]; then
            echo "error=jobs still wait in the queue the app uses now (\$ready to do, \$later for a later time), and they would be left behind: nothing was changed. Run this again when they are done, or leave the queues as they are"; exit 1
          fi
        fi

        # 2. Does the app work with the new settings? Tried on the side: the site doesn't notice.
        out=\$(for i in "\${!names[@]}"; do if [ -n "\${values[\$i]}" ]; then export "\${names[\$i]}=\${values[\$i]}"; fi; done
          export APP_CONFIG_CACHE=bootstrap/cache/server-kit-none.php SK_WANT="\$q|\$c|\$s"
          if [ "\$(get "\$cachekey")" != "\$c" ]; then export SK_EMPTY=yes; fi; laravel try 2>&1) || true
        if [ "\$(value "\$out" works)" != yes ]; then
          why=\$(value "\$out" error); echo "error=the app doesn't work with the new settings, so nothing was changed: \${why:-\$(printf '%s' "\$out" | grep -v '^\$' | tail -1 | cut -c1-200)}"; exit 1
        fi

        # 3. Its .env, with the old one kept until the site has answered.
        install -d -m 700 "\$state"
        ( umask 077; cat "\$f" > "\$state/\$id.undo"
          for i in 0 1 2; do v=\$(get "\${names[\$i]}"); if [ "\$v" = redis ]; then v=\$(sed -n "s/^\${names[\$i]}=//p" "\$state/\$id.before" 2>/dev/null | tail -1); fi; if [ -n "\$v" ]; then echo "\${names[\$i]}=\$v"; fi; done > "\$state/\$id.new"
          mv "\$state/\$id.new" "\$state/\$id.before" )
        for i in "\${!names[@]}"; do if [ -n "\${values[\$i]}" ]; then put "\${names[\$i]}" "\${values[\$i]}"; fi; done
        if ! pick_up; then
          cat "\$state/\$id.undo" > "\$f"; pick_up || true; rm -f "\$state/\$id.undo"
          echo "error=Laravel couldn't rebuild its config with the new settings, so the old ones are back: \$(printf '%s' "\$cached" | grep -v '^\\s*\$' | tail -1 | cut -c1-200)"; exit 1
        fi

        # 4. A page that was being made may still have put a job in the old queue.
        if [ -n "\$old" ]; then
          sleep 2
          out=\$(laravel ask "\$old" 2>&1) || true
          left=\$(value "\$out" ready); queues=\$(value "\$out" queues)
          if [ "\${left:-0}" != 0 ] && [ -n "\$queues" ]; then
            runuser -u "\$user" -- sh -c 'umask 007; cd "\$1" && timeout 90 php artisan queue:work "\$2" --queue="\$3" --stop-when-empty --tries=3' _ "\$d" "\$old" "\$queues" >/dev/null 2>&1 </dev/null || true
            echo "step=\$left job(s) that arrived meanwhile: done from the old queue"
          fi
        fi
        echo "state=switched"
        ROOT
        SH;
    }

    /** The site answers: the kept .env can go. */
    public static function done(Server $server): string
    {
        return Provision::prelude().'id=$(printf %s '.escapeshellarg((string) $server->path).' | md5sum | cut -c1-12); asroot rm -f '.self::STATE.'/"$id.undo"';
    }

    /** The site doesn't answer any more: the .env from before, and everything reads it again. */
    public static function undo(Server $server): string
    {
        $path = escapeshellarg((string) $server->path);
        $user = escapeshellarg(Provision::appUser($server));
        $state = self::STATE;
        $workers = AppProcesses::script($server);
        $env = self::env();

        return Provision::prelude().<<<SH
        asroot bash -s <<'ROOT'
        set -e
        app={$path}; user={$user}; state={$state}
        asroot() { "\$@"; }
        d="\$app"; [ -d "\$d/current" ] && d="\$d/current"
        f="\$d/.env"
        id=\$(printf %s "\$app" | md5sum | cut -c1-12)
        {$workers}
        {$env}
        if [ ! -f "\$state/\$id.undo" ]; then echo "error=the .env from before isn't there any more"; exit 1; fi
        cat "\$state/\$id.undo" > "\$f"
        pick_up || { echo "error=the old .env is back, but Laravel couldn't rebuild its config: \$(printf '%s' "\$cached" | tail -1 | cut -c1-200)"; exit 1; }
        rm -f "\$state/\$id.undo"
        echo "step=the app's settings are as they were before"
        ROOT
        SH;
    }

    /** Shell (as root, with $d, $f and $user set): get KEY, put KEY VALUE, and pick_up, after which everything uses the new .env. */
    private static function env(): string
    {
        return <<<'SH'
        get() { sed -n "s/^$1=//p" "$f" | tail -1 | tr -d "\"'\r"; }
        put() {
          t=$(mktemp)
          K="$1" L="$1=$2" awk 'index($0, ENVIRON["K"] "=") == 1 { if (!done) print ENVIRON["L"]; done = 1; next } { print } END { if (!done) print ENVIRON["L"] }' "$f" > "$t"
          cat "$t" > "$f"; rm -f "$t"   # it keeps its owner and mode
        }
        pick_up() {
          cached=
          if [ -f "$d/bootstrap/cache/config.php" ]; then
            cached=$(runuser -u "$user" -- sh -c 'umask 007; cd "$1" && php artisan config:cache --no-interaction' _ "$d" 2>&1 </dev/null) || return 1
          fi
          for unit in $(systemctl list-units --type=service --no-legend --plain 'php*-fpm.service' | awk '{print $1}'); do systemctl reload "$unit" || true; done
          # Workers read their settings when they start. Told to stop, each finishes its job, and systemd (or Supervisor) starts it again.
          for p in $(ours '[a]rtisan (queue:work|horizon)'); do kill -TERM "$p" 2>/dev/null || true; done
        }
        SH;
    }

    /**
     * Asked of the app itself, so its own settings count. SK_DO=ask: how many jobs wait (SK_QUEUE: in that connection).
     * SK_DO=try: is everything set as wanted, and does writing and reading work? Then SK_EMPTY=yes empties the cache it moves to.
     */
    private const PHP = <<<'PHP'
        <?php
        error_reporting(0);
        $line = fn (string $key, string $value) => print("\n{$key}=".str_replace(["\r", "\n"], ' ', $value)."\n");
        try {
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('SK_DO') === 'ask') {
                $name = getenv('SK_QUEUE') ?: (string) config('queue.default');
                $queue = (array) config("queue.connections.{$name}");
                $ready = $later = 0;
                $names = [];
                if (($queue['driver'] ?? '') === 'database') {
                    $jobs = fn () => Illuminate\Support\Facades\DB::connection($queue['connection'] ?? null)->table($queue['table'] ?? 'jobs');
                    $later = $jobs()->whereNull('reserved_at')->where('available_at', '>', time())->count();
                    $ready = $jobs()->count() - $later;
                    $names = $jobs()->distinct()->pluck('queue')->all();
                } elseif (($queue['driver'] ?? '') === 'redis') {
                    $redis = Illuminate\Support\Facades\Redis::connection($queue['connection'] ?? null);
                    foreach ((array) $redis->keys('queues:*') as $key) {
                        $names[] = preg_replace('/:(delayed|reserved|notify)$/', '', substr($key, strrpos($key, 'queues:') + 7));
                    }
                    foreach ($names = array_values(array_unique($names)) as $one) {
                        $ready += $redis->llen("queues:{$one}") + $redis->zcard("queues:{$one}:reserved") + $redis->zcount("queues:{$one}:delayed", '-inf', time());
                        $later += $redis->zcount("queues:{$one}:delayed", '('.time(), '+inf');
                    }
                } elseif (! in_array($queue['driver'] ?? '', ['sync', 'null', 'deferred', 'background'], true)) {
                    throw new RuntimeException('its jobs are in '.($queue['driver'] ?? $name));
                }
                $line('name', in_array($queue['driver'], ['database', 'redis'], true) ? $name : '');
                $line('ready', (string) $ready);
                $line('later', (string) $later);
                $line('queues', implode(',', $names));
                $line('read', 'yes');
                exit;
            }
            [$q, $c, $s] = explode('|', getenv('SK_WANT'));
            foreach (['queue.default' => [$q, 'QUEUE_CONNECTION'], 'cache.default' => [$c, 'CACHE_STORE'], 'session.driver' => [$s, 'SESSION_DRIVER']] as $key => [$want, $name]) {
                if ($want !== '' && config($key) !== $want) {
                    throw new RuntimeException("config/".strtok($key, '.').".php doesn't read {$name} from .env");
                }
            }
            $redis = in_array('redis', [$q, $c, $s], true);
            foreach ($redis ? ['default' => 'REDIS_DB', 'cache' => 'REDIS_CACHE_DB'] : [] as $key => $name) {
                if ((string) config("database.redis.{$key}.database") !== (string) getenv($name)) {
                    throw new RuntimeException("config/database.php doesn't read {$name} from .env for the redis connection '{$key}', so sites on this server could mix");
                }
            }
            if ($q !== '' && $q !== 'sync') {
                Illuminate\Support\Facades\Queue::connection()->size();
            }
            if ($c !== '') {
                $store = Illuminate\Support\Facades\Cache::store();
                $store->put('server-kit-try', 'works', 20);
                if ($store->get('server-kit-try') !== 'works') {
                    throw new RuntimeException("the cache '{$c}' doesn't keep what is put in it");
                }
                $store->forget('server-kit-try');
            }
            if ($s === 'redis') {
                Illuminate\Support\Facades\Redis::connection(config('session.connection'))->ping();
            } elseif ($s === 'database') {
                Illuminate\Support\Facades\DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->limit(1)->get();
            }
            // The cache it moves to may hold what it knew the last time it was used: old by now. Only one that is this
            // app's alone: emptying Memcached, for example, would empty it for every site.
            if (getenv('SK_EMPTY') === 'yes' && in_array(config("cache.stores.{$c}.driver"), ['database', 'file', 'redis'], true)) {
                Illuminate\Support\Facades\Cache::store()->flush();
            }
            $line('works', 'yes');
        } catch (Throwable $e) {
            $line('error', substr($e->getMessage(), 0, 200));
        }
        PHP;

    /** Only what the command needs when setup has run before: the program, PHP's extension for it, and PHP-FPM told of it. */
    public static function installAlone(Server $server): string
    {
        $package = self::PROGRAMS[self::of($server) ?? 'valkey']['package'];
        // Only when something is missing: Ubuntu's own updates may be busy with the list of packages.
        $update = "if ! command -v {$package} >/dev/null || ! php -m | grep -qx redis; then apt_get update >/dev/null; fi\n";

        return Provision::prelude().$update.self::install($server)."\n".<<<'SH'
        if ! php -m | grep -qx redis; then
          apt_get install --no-install-recommends php-redis >/dev/null
          echo "step=PHP's redis extension installed"
        fi
        SH."\n".DeployScripts::reloadPhp();
    }
}
