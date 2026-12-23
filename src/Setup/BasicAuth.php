<?php

namespace PaulBonnette\ServerKit\Setup;

use Illuminate\Http\Client\PendingRequest;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * A user name and password in front of a whole site (a staging copy nobody should find), asked by the web server itself
 * before the app sees the request. SERVER_KIT_n_BASIC_AUTH=user:password in .env. Only a bcrypt hash goes to the server:
 * the password stays in .env (this computer), and server-kit uses it to check the site from here.
 * Paths that must stay open (a payment webhook, the app's /up) are listed in app.basic_auth_open.
 */
final class BasicAuth
{
    /** @return array{0: string, 1: string}|null [user, password] */
    public static function credentials(Server $server): ?array
    {
        $value = (string) $server->setting('app.basic_auth', '');
        if ($value === '' || ! str_contains($value, ':')) {
            return null;
        }
        [$user, $password] = explode(':', $value, 2);

        return [$user, $password];
    }

    /** What is wrong with the setting, in plain words, or null. */
    public static function problem(Server $server): ?string
    {
        $value = (string) $server->setting('app.basic_auth', '');
        $name = $server->name;
        if ($value === '') {
            return null;
        }
        if (! str_contains($value, ':')) {
            return "{$name}'s password for the site (SERVER_KIT_n_BASIC_AUTH) must be user:password. Run: composer server edit {$name} --basic-auth=user:PASSWORD";
        }
        [$user, $password] = explode(':', $value, 2);
        if (! preg_match('/^[A-Za-z0-9._-]{1,32}$/', $user)) {
            return "{$name}'s site user name must be letters, digits, dots, dashes and underscores (up to 32). Run: composer server edit {$name} --basic-auth=user:PASSWORD";
        }
        if (strlen($password) < 8) {
            return "{$name}'s site password is shorter than 8 characters: bots guess those. Run: composer server edit {$name} --basic-auth={$user}:A_LONGER_PASSWORD";
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $password) || strlen($password) > 72) {
            return "{$name}'s site password can't have control characters and can be up to 72 characters. Run: composer server edit {$name} --basic-auth={$user}:ANOTHER_PASSWORD";
        }
        foreach (self::open($server) as $path) {
            if (! preg_match('#^/[A-Za-z0-9._~/-]*(\*)?$#', $path) || (str_contains($path, '*') && ! str_ends_with($path, '/*'))) {
                return "app.basic_auth_open has '{$path}': a path starts with / and is exact (/up) or ends with /* (/webhooks/*).";
            }
        }

        return null;
    }

    /** Paths left open without a password. @return list<string> */
    public static function open(Server $server): array
    {
        return array_values(array_filter(array_map('strval', (array) $server->setting('app.basic_auth_open', []))));
    }

    /**
     * The same hash every time for the same name, user and password (so setup finds nothing to change the second time):
     * bcrypt with a salt taken from them. $2a$ is the spelling Caddy, Go and glibc all read.
     */
    public static function hash(Server $server): string
    {
        [$user, $password] = self::credentials($server) ?? ['', ''];
        $alphabet = './ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $bytes = hash('sha256', "server-kit|{$server->name}|{$user}|{$password}", true);
        $salt = '';
        for ($i = 0; $i < 22; $i++) {
            $salt .= $alphabet[ord($bytes[$i]) % 64];
        }

        return '$2a$10$'.substr(crypt($password, '$2y$10$'.$salt), 7);
    }

    /** The lines for a Caddy site block. (`basicauth`, the name every Caddy 2 reads; newer ones call it basic_auth and still take this.) */
    public static function caddy(Server $server): string
    {
        $credentials = self::credentials($server);
        if ($credentials === null || self::problem($server) !== null) {
            return '';
        }
        $matcher = '';
        $open = self::open($server);
        if ($open !== []) {
            $matcher = "\t@sk_protected {\n\t\tnot path ".implode(' ', $open)."\n\t}\n";
        }

        return $matcher."\tbasicauth ".($open !== [] ? '@sk_protected ' : '')."{\n\t\t{$credentials[0]} ".self::hash($server)."\n\t}\n";
    }

    /** Lines for nginx's http level (before the server block): the variable that says whether a request needs the password. */
    public static function nginxMap(Server $server): string
    {
        if (self::credentials($server) === null || self::problem($server) !== null) {
            return '';
        }
        $var = self::variable($server);
        $lines = '';
        foreach (self::open($server) as $path) {
            $regex = str_ends_with($path, '/*') ? '^'.preg_quote(substr($path, 0, -1), '/') : '^'.preg_quote($path, '/').'(\?|$)';
            $lines .= "    \"~{$regex}\" off;\n";
        }

        // $request_uri is the address as it was asked, so it still reads /up after nginx hands it on to index.php.
        return "map \$request_uri \${$var} {\n    default \"Restricted\";\n{$lines}}\n\n";
    }

    /** The server-block line that asks for it. */
    public static function nginxLines(Server $server): string
    {
        if (self::credentials($server) === null || self::problem($server) !== null) {
            return '';
        }

        return 'auth_basic $'.self::variable($server).";\n    auth_basic_user_file ".self::htpasswd($server).";\n";
    }

    public static function htpasswd(Server $server): string
    {
        return "/etc/nginx/server-kit-{$server->name}.htpasswd";
    }

    /** The htpasswd file's content, or null when no password is set. */
    public static function htpasswdContent(Server $server): ?string
    {
        $credentials = self::credentials($server);

        return $credentials === null || self::problem($server) !== null ? null : "{$credentials[0]}:".self::hash($server)."\n";
    }

    private static function variable(Server $server): string
    {
        return 'sk_auth_'.preg_replace('/[^A-Za-z0-9]/', '_', $server->name);
    }

    /** A request to this server's site, with the password when it has one. */
    public static function apply(PendingRequest $request, Server $server): PendingRequest
    {
        $credentials = self::credentials($server);

        return $credentials === null ? $request : $request->withBasicAuth($credentials[0], $credentials[1]);
    }
}
