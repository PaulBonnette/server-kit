<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * What a Laravel app often gets wrong the day it goes live, read from the server: keys defined twice in
 * .env (only the first counts), keys that .env.example has and .env hasn't, placeholder values, mail that goes
 * nowhere, jobs run inside the request, sessions or cache that forget, payment keys in test mode on a production
 * site, migrations not run, queue workers older than the cached config, and a storage link that isn't there.
 * Only the NAMES of keys are ever printed, never a value (the mailer, queue and cache drivers aside, which hold no secret).
 */
class Preflight extends Check
{
    public function name(): string { return 'preflight'; }

    public function category(): string { return 'laravel'; }

    public function applies(Server $server): bool
    {
        return $server->app === 'laravel' && $server->path !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Edit it: composer server env --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        $path = self::arg((string) $server->path);
        $user = escapeshellarg(Provision::appUser($server));
        $migrations = $server->setting('app.preflight_migrations', true)
            ? <<<'SH'
            out=$(asroot runuser -u USER -- sh -c 'cd "$1" && timeout 30 php artisan migrate:status --no-interaction 2>&1' _ "$d")
            if [ $? -ne 0 ] || printf '%s' "$out" | grep -qiE 'SQLSTATE|could not find driver|Connection refused|Access denied|Command .* not defined'; then echo "migrations=unknown"
            else echo "migrations=$(printf '%s\n' "$out" | grep -cE 'Pending|\| No +\|' || true)"; fi
            SH : '';
        $migrations = str_replace('USER', $user, $migrations);

        return <<<SH
        base={$path}; d="\$base"; [ -d "\$d/current" ] && d="\$d/current"
        if [ ! -d "\$d" ]; then echo "NO-DIR=yes"; exit 0; fi
        if ! asroot test -r "\$d/.env"; then echo "NO-ENV=yes"; exit 0; fi
        ex="\$d/.env.example"; files="\$ex \$d/.env"; asroot test -f "\$ex" || { ex=; files="\$d/.env"; }
        # Names only, never values (apart from a few drivers).
        asroot awk -v ex="\$ex" '
          function clean(line,   k, v) {
            sub(/^[ \\t]*(export[ \\t]+)?/, "", line); k = line; sub(/=.*/, "", k); v = substr(line, length(k) + 2)
            gsub(/\\r/, "", v); sub(/^[ \\t]+/, "", v)
            if (v ~ /^"/) { sub(/^"/, "", v); sub(/".*/, "", v) } else if (v ~ /^\\047/) { sub(/^\\047/, "", v); sub(/\\047.*/, "", v) } else { sub(/[ \\t]+#.*/, "", v); sub(/[ \\t]+$/, "", v) }
            KEY = k; VAL = v
          }
          /^[ \\t]*(export[ \\t]+)?[A-Za-z_][A-Za-z0-9_]*=/ {
            clean(\$0)
            if (ex != "" && FILENAME == ex) { example[KEY] = 1; next }
            if (++seen[KEY] == 2) print "dup=" KEY
            if (seen[KEY] > 1) next
            val[KEY] = VAL; lower = tolower(VAL)
            if (lower ~ /^(changeme|change-me|change_me|replace-me|replace_me|xxx+|todo|tbd)\$/ || VAL ~ /^<.*>\$/ || lower ~ /^your[-_ ]/) print "placeholder=" KEY
            if (KEY ~ /(PASS|SECRET)/ && lower ~ /^(password|secret|root|admin|123456|laravel)\$/) print "weak=" KEY
            if (VAL ~ /^(pk|sk|rk)_test_/ || (KEY ~ /MOLLIE/ && VAL ~ /^test_/)) print "testkey=" KEY
            if (KEY ~ /(PAYPAL|PADDLE|BRAINTREE|MOLLIE|STRIPE|SQUARE|LEMON|PAYMENT).*(SANDBOX|_ENV|_MODE)\$/ && lower ~ /^(true|1|sandbox|test)\$/) print "testkey=" KEY
          }
          END {
            for (k in example) if (!(k in seen)) print "missing=" k
            print "has_example=" (ex != "" ? "yes" : "no")
            n = split("APP_ENV MAIL_MAILER QUEUE_CONNECTION CACHE_STORE CACHE_DRIVER SESSION_DRIVER", names, " ")
            for (i = 1; i <= n; i++) if (names[i] in val) print "v_" names[i] "=" val[names[i]]
          }' \$files 2>/dev/null | sort -u
        # Migrations (run as the app user, so its own settings apply).
        {$migrations}
        # Queue workers started before the config was last cached may run old code and old settings.
        c="\$d/bootstrap/cache/config.php"
        oldest=0
        for pid in \$(pgrep -f 'artisan (queue:work|horizon)' 2>/dev/null); do
          t=\$(stat -c %Y /proc/\$pid 2>/dev/null) && { [ "\$oldest" -eq 0 ] || [ "\$t" -lt "\$oldest" ]; } && oldest=\$t
        done
        echo "workers_oldest=\$oldest"
        echo "config_cached=\$(asroot stat -c %Y "\$c" 2>/dev/null || echo 0)"
        # Files uploaded to storage/app/public need the public/storage link to be reachable.
        if [ -n "\$(ls -A "\$d/storage/app/public" 2>/dev/null | grep -v '^.gitignore\$' | head -1)" ] && [ ! -e "\$d/public/storage" ]; then echo "storage_link=missing"; fi
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $lines = $output->lines();
        $p = $output->pairs();
        if (isset($p['NO-DIR']) || isset($p['NO-ENV'])) {
            return Result::skip('no app or .env on the server yet (see the app-env check)');
        }
        $names = fn (string $prefix) => array_values(array_unique(array_map(fn ($l) => substr($l, strlen($prefix)), array_filter($lines, fn ($l) => str_starts_with($l, $prefix)))));
        $list = fn (array $items) => implode(', ', array_slice($items, 0, 8)).(count($items) > 8 ? ', …' : '');
        $edit = "Edit it: composer server env --server={$server->name}";
        // What the app says it is (the app-env check complains when that isn't what the server expects).
        $appEnv = strtolower($p['v_APP_ENV'] ?? '');
        $production = in_array($appEnv, ['production', 'prod'], true) || ($appEnv === '' && strtolower((string) $server->setting('app.expect_env', '')) === 'production');
        $results = [];

        if ($dup = $names('dup=')) {
            $results[] = Result::warn('defined twice in .env, and only the first counts: '.$list($dup))->withHint($edit);
        }
        if ($missing = $names('missing=')) {
            $results[] = Result::warn('in .env.example but not in .env (a new setting nobody set?): '.$list($missing))->withHint($edit);
        }
        if ($weak = $names('weak=')) {
            $results[] = Result::fail('a password or secret that anyone would guess: '.$list($weak))->withHint($edit);
        }
        if ($placeholder = $names('placeholder=')) {
            $results[] = Result::warn('still a placeholder value: '.$list($placeholder))->withHint($edit);
        }
        if ($production) {
            if ($test = $names('testkey=')) {
                $results[] = Result::fail('payment keys or modes for testing on a production site: '.$list($test))->withHint($edit);
            }
            $mailer = strtolower($p['v_MAIL_MAILER'] ?? '');
            if (in_array($mailer, ['log', 'array'], true)) {
                $results[] = Result::warn("MAIL_MAILER is '{$mailer}': the app's emails go nowhere")->withHint($edit);
            }
            $session = strtolower($p['v_SESSION_DRIVER'] ?? '');
            if ($session === 'array') {
                $results[] = Result::fail("SESSION_DRIVER is 'array': nobody stays logged in")->withHint($edit);
            }
            $cache = strtolower($p['v_CACHE_STORE'] ?? $p['v_CACHE_DRIVER'] ?? '');
            if ($cache === 'array') {
                $results[] = Result::warn("the cache is 'array': nothing is cached between requests")->withHint($edit);
            }
        }
        if (strtolower($p['v_QUEUE_CONNECTION'] ?? '') === 'sync' && (int) $server->setting('app.queue_workers', 0) > 0) {
            $results[] = Result::warn("QUEUE_CONNECTION is 'sync': jobs run inside the request, and the queue workers have nothing to do")->withHint($edit);
        }

        if (isset($p['migrations']) && $p['migrations'] !== 'unknown' && (int) $p['migrations'] > 0) {
            $n = (int) $p['migrations'];
            $results[] = Result::fail("{$n} migration".($n === 1 ? '' : 's').' not run: the app may fail on pages that need them')
                ->withHint("Run: composer server run --server={$server->name} -- 'cd {$server->path} && sudo -u ".Provision::appUser($server)." php artisan migrate --force'  (or deploy again)");
        }
        $oldest = (int) ($p['workers_oldest'] ?? 0);
        $cached = (int) ($p['config_cached'] ?? 0);
        if ($oldest > 0 && $cached > 0 && $oldest < $cached - 120) {
            $results[] = Result::warn('queue workers started before the config was last cached, so they may still run old code and settings')
                ->withHint("Run: composer server run --server={$server->name} -- 'cd {$server->path} && sudo -u ".Provision::appUser($server)." php artisan queue:restart'");
        }
        if (($p['storage_link'] ?? '') === 'missing') {
            $results[] = Result::warn('files are in storage/app/public but public/storage is missing, so they can\'t be reached from the web')
                ->withHint("Run: composer server run --server={$server->name} -- 'cd {$server->path} && sudo -u ".Provision::appUser($server)." php artisan storage:link'");
        }

        $unknown = ($p['migrations'] ?? '') === 'unknown' ? ' (migrations not checked: the app or its database did not answer)' : '';

        return Result::worst($results, 'no leftovers, test keys or unrun migrations'.$unknown);
    }
}
