<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * The app's .env has production settings: APP_ENV, debugging off, an app key,
 * APP_URL matching the site, secure session cookies on an HTTPS site, no
 * forced debug bar, a database password, the values in app.env, and a config
 * cache that isn't older than .env. Only those lines are read; for the key and
 * the database password only whether they're set, never their values.
 */
class AppEnvironment extends Check
{
    /** Read and shown (not secret). */
    private const KEYS = ['APP_ENV', 'APP_DEBUG', 'APP_URL', 'SESSION_SECURE_COOKIE', 'DEBUGBAR_ENABLED', 'DB_CONNECTION'];

    public function name(): string
    {
        return 'app-env';
    }

    public function category(): string
    {
        return 'laravel';
    }

    public function applies(Server $server): bool
    {
        return true;   // without an app folder: says so
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server deploy --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        if ($server->path === null) {
            return null;
        }
        $path = self::arg($server->path);
        $keys = implode('|', array_unique([...self::KEYS, ...array_keys(self::required($server))]));

        // Dotenv uses a key's first line, so only the first one of each is printed.
        return <<<SH
        d={$path}; [ -d "\$d/current" ] && d="\$d/current"
        if [ ! -d "\$d" ]; then echo "NO-DIR=\$d"; exit 0; fi
        # .env belongs to the app user and may not be readable by the login user.
        if ! asroot test -r "\$d/.env"; then echo "NO-ENV=\$d/.env"; exit 0; fi
        asroot grep -E '^({$keys})=' "\$d/.env" | awk -F= '!seen[\$1]++'
        # Secrets: how long the key is and whether there's a password, never the values.
        echo "KEY_LENGTH=\$(asroot awk '/^APP_KEY=/ { v = substr(\$0, 9); gsub(/["\\047\\r ]/, "", v); print length(v); exit }' "\$d/.env")"
        echo "DB_PASSWORD_SET=\$(asroot grep -cE '^DB_PASSWORD="?[^"[:space:]]' "\$d/.env")"
        c="\$d/bootstrap/cache/config.php"
        if asroot test -f "\$c" && asroot test "\$d/.env" -nt "\$c"; then echo "STALE_CACHE=yes"; fi
        echo "MODE=\$(asroot stat -c %a "\$d/.env")"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($server->path === null || $output === null) {
            return Result::warn('no app folder set, so nothing is deployed')
                ->withHint("composer server deploy --server={$server->name}  (asks for it)");
        }
        $p = $output->pairs();
        if (isset($p['NO-DIR'])) {
            return Result::fail("app folder {$p['NO-DIR']} does not exist");
        }
        if (isset($p['NO-ENV'])) {
            return Result::fail("{$p['NO-ENV']} is missing or not readable")
                ->withHint("composer server deploy --server={$server->name}  (makes it the first time)");
        }

        $value = fn (string $key) => isset($p[$key]) ? trim($p[$key], " \"'\r") : null;
        $on = fn (?string $v) => in_array(strtolower((string) $v), ['true', '1', 'on', 'yes', '(true)'], true);
        $set = [];   // what to change in .env, for the one command that opens it
        $env = (string) $value('APP_ENV');
        $debug = $on($value('APP_DEBUG')) ? 'true' : 'false';
        $problems = [];

        $expect = $server->setting('app.expect_env');
        if ($expect && $env !== $expect) {
            $problems[] = Result::fail("APP_ENV is '{$env}' (expected '{$expect}')");
            $set['APP_ENV'] = (string) $expect;
        }
        if ($server->setting('app.debug_must_be_off', true) && $debug === 'true') {
            $problems[] = Result::fail('APP_DEBUG is on: error pages show secrets');
            $set['APP_DEBUG'] = 'false';
        }
        if ($on($value('DEBUGBAR_ENABLED'))) {
            $problems[] = Result::fail('DEBUGBAR_ENABLED is on: every page shows queries and request data');
            $set['DEBUGBAR_ENABLED'] = 'false';
        }
        if (isset($p['KEY_LENGTH']) && (int) $p['KEY_LENGTH'] < 32) {
            $problems[] = Result::fail('APP_KEY is missing or too short: sessions and encrypted data are not safe')
                ->withHint("composer server run --server={$server->name} -- 'cd {$server->path} && sudo -u ".self::owner($server).' php artisan key:generate --force && sudo -u '.self::owner($server)." php artisan config:cache'  (makes a new key: everyone is logged out, and data encrypted with the old one can't be read)");
        }

        // The site's address: links, redirects and cookies use it.
        $url = $server->url !== null ? rtrim(strtolower($server->url), '/') : null;
        $appUrl = rtrim(strtolower((string) $value('APP_URL')), '/');
        if ($url !== null && $appUrl !== $url) {
            $problems[] = Result::warn('APP_URL is '.($appUrl === '' ? 'not set' : "'{$appUrl}'")." (expected '{$url}')");
            $set['APP_URL'] = $url;
        }
        if ($url !== null && str_starts_with($url, 'https://') && ! $on($value('SESSION_SECURE_COOKIE'))) {
            $problems[] = Result::warn('SESSION_SECURE_COOKIE is not true: the session cookie may be sent over plain HTTP');
            $set['SESSION_SECURE_COOKIE'] = 'true';
        }

        $connection = strtolower((string) ($value('DB_CONNECTION') ?? 'sqlite'));
        if (in_array($connection, ['mysql', 'mariadb', 'pgsql', 'sqlsrv'], true) && (int) ($p['DB_PASSWORD_SET'] ?? 1) === 0) {
            $problems[] = Result::warn("DB_PASSWORD is empty ({$connection})");
            $set['DB_PASSWORD'] = null;
        }

        // Values this project requires (app.env).
        foreach (self::required($server) as $key => $want) {
            $have = $value($key);
            if ($have === null || strcasecmp($have, $want) !== 0) {
                $problems[] = Result::fail("{$key} is ".($have === null ? 'not set' : "'{$have}'")." (expected '{$want}')");
                $set[$key] = $want;
            }
        }

        if ($set !== []) {
            $values = implode(', ', array_map(fn ($key, $to) => $to === null ? "{$key} to the password" : "{$key}={$to}", array_keys($set), $set));
            // No message of its own: it is the way out of the problems above.
            $problems[] = Result::warn('')->withHint("Run: composer server env --server={$server->name}  (in the editor set {$values}; the config cache is rebuilt after a change)");
        }

        // .env holds the app key and passwords: the app user and www-data only.
        $mode = $p['MODE'] ?? '';
        if ($mode !== '' && (int) substr($mode, -1) !== 0) {
            $problems[] = Result::fail(".env can be read by every user on the server (mode {$mode})")
                ->withHint("composer server run --server={$server->name} -- sudo chmod 640 {$server->path}/.env");
        }

        // With a config cache, Laravel doesn't read .env: changes since it was made don't count yet.
        if (isset($p['STALE_CACHE'])) {
            $problems[] = Result::warn('.env changed after the config was cached: the app still uses the old values')
                ->withHint("composer server cache --server={$server->name}");
        }

        return Result::worst($problems, "APP_ENV={$env}, APP_DEBUG={$debug}, production settings");
    }

    /** @return array<string, string> app.env: KEY => value the .env must have (bad key names left out) */
    public static function required(Server $server): array
    {
        $required = [];
        foreach ((array) $server->setting('app.env', []) as $key => $value) {
            if (is_string($key) && preg_match('/^[A-Z][A-Z0-9_]*$/', $key) && is_scalar($value)) {
                $required[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        return $required;
    }

    private static function owner(Server $server): string
    {
        return Provision::appUser($server);
    }
}
