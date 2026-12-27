<?php

namespace PaulBonnette\ServerKit;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;
use Throwable;

/**
 * /.well-known/security.txt (RFC 9116): where people can report a security problem with the site. The contact is
 * SERVER_KIT_n_SECURITY_CONTACT in .env, a page or an email address: without one there is no file. server-kit makes it
 * on the server, not in the project, and every deploy renews it, so its end date never comes on a site that is
 * looked after. A file the project has itself is never touched.
 */
final class SecurityTxt
{
    public const PATH = '/.well-known/security.txt';

    /** In the first line of every file server-kit makes, and in no other. */
    public const MARK = 'Made by server-kit';

    /** The standard asks for less than a year. */
    public const DAYS = 360;

    /** Warn this long before it ends. */
    public const WARN_DAYS = 30;

    /** For a site people can see, over https: not a staging copy behind a password. */
    public static function appliesTo(Server $server): bool
    {
        return $server->app === 'laravel' && $server->path !== null && $server->url !== null
            && ! Provision::isPlain($server) && (string) $server->setting('app.basic_auth', '') === '';
    }

    public static function url(Server $server): string
    {
        return rtrim((string) $server->url, '/').self::PATH;
    }

    /** The contact in .env, in full: https://example.com/contact or mailto:you@example.com. Null when there is none. */
    public static function contact(Server $server): ?string
    {
        $value = trim((string) $server->setting('security_contact', ''));

        return $value === '' ? null : self::full($value, $server);
    }

    public static function full(string $value, Server $server): string
    {
        return match (true) {
            str_starts_with($value, '/') => rtrim((string) $server->url, '/').$value,
            filter_var($value, FILTER_VALIDATE_EMAIL) !== false => "mailto:{$value}",
            default => $value,
        };
    }

    /** What is wrong with how a contact is written (in full), or null. */
    public static function problem(string $contact): ?string
    {
        if (preg_match('/^mailto:(.+)$/i', $contact, $m) === 1) {
            return filter_var($m[1], FILTER_VALIDATE_EMAIL) !== false ? null : "{$m[1]} is not an email address";
        }
        // No spaces, quotes or # in it: it goes in .env and in a file that is read line by line.
        $fits = preg_match('~^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._\~!&()*+,;=:@%/?-]*)?$~', $contact) === 1;

        return $fits ? null : "{$contact} is not a page of the site (/contact), a full address (https://…) or an email address";
    }

    public static function isEmail(string $contact): bool
    {
        return stripos($contact, 'mailto:') === 0;
    }

    /** As people read it: the page, or the address without mailto: */
    public static function shown(string $contact): string
    {
        return self::isEmail($contact) ? substr($contact, 7) : $contact;
    }

    /**
     * What is wrong with the page people are sent to, as they see it, or null. Redirects are followed, except to a
     * login: who finds a problem has no account.
     */
    public static function pageProblem(string $url, Server $server): ?string
    {
        $own = strtolower((string) parse_url($url, PHP_URL_HOST)) === strtolower((string) parse_url((string) $server->url, PHP_URL_HOST));
        $at = $url;
        for ($i = 0; $i < 6; $i++) {
            try {
                $page = Http::timeout(8)->withHeaders(['Accept' => 'text/html'])->withoutRedirecting()->get($at);
            } catch (Throwable) {
                return "its contact page doesn't answer: {$url}";
            }
            $status = $page->status();
            if ($status >= 300 && $status < 400 && $page->header('Location') !== '') {
                $at = (string) UriResolver::resolve(new Uri($at), new Uri($page->header('Location')));
                if (preg_match('~/(login|log-in|signin|sign-in)(/|$)~i', (string) parse_url($at, PHP_URL_PATH)) === 1) {
                    return "its contact page needs a login: {$url}";
                }

                continue;
            }
            if ($status === 401) {
                return "its contact page needs a login: {$url}";
            }

            // Another site may turn programs away and still let people in: no proof that the page is gone.
            return $status === 200 || (! $own && in_array($status, [403, 429], true)) ? null : "its contact page answers {$status}: {$url}";
        }

        return "its contact page only redirects: {$url}";
    }

    /** The file. $now: a timestamp. */
    public static function text(Server $server, string $contact, int $now): string
    {
        return '# '.self::MARK.". Every deploy renews it.\n"
            ."Contact: {$contact}\n"
            .'Expires: '.gmdate('Y-m-d\TH:i:s\Z', $now + self::DAYS * 86400)."\n"
            .'Canonical: '.self::url($server)."\n";
    }

    /**
     * What a security.txt says. A page that is no security.txt (an app that answers every address with its own page)
     * says nothing.
     *
     * @return array{contacts: list<string>, expires: ?int, own: bool}|null own: not made by server-kit
     */
    public static function parse(string $body): ?array
    {
        if (preg_match('/^\s*</', $body) === 1) {
            return null;
        }
        preg_match_all('/^Contact:[ \t]*(\S+)/mi', $body, $contacts);
        $expires = preg_match('/^Expires:[ \t]*(\S.*?)\s*$/mi', $body, $m) === 1 ? strtotime($m[1]) : false;

        return ['contacts' => $contacts[1], 'expires' => $expires === false ? null : $expires, 'own' => ! str_contains($body, self::MARK)];
    }

    /**
     * Puts the file in public/.well-known, as the app user. Git on the server is told to look past it, so it is not a
     * change to the code, and a file the project adds later simply takes its place. Says made=yes (or own: the project
     * has one, left alone), and was=CONTACT when it replaces one.
     */
    public static function script(Server $server, string $text): string
    {
        $path = escapeshellarg((string) $server->path);
        $mark = escapeshellarg(self::MARK);
        $content = base64_encode($text);
        $file = 'public'.self::PATH;

        return DeployScripts::asUser(Provision::appUser($server), <<<SH
        set -e
        d={$path}; [ -d "\$d/current" ] && d="\$d/current"
        cd "\$d" 2>/dev/null && [ -f artisan ] || { echo "error=nothing is deployed yet. Run: composer server deploy {$server->name}"; exit 1; }
        f={$file}
        if git ls-files --error-unmatch "\$f" >/dev/null 2>&1 || { [ -e "\$f" ] && ! grep -q {$mark} "\$f"; }; then echo made=own; exit 0; fi
        [ ! -e "\$f" ] || echo "was=\$(sed -n 's/^Contact: *//p' "\$f" | head -1)"
        umask 022
        mkdir -p "\$(dirname "\$f")"
        if x=\$(git rev-parse --git-path info/exclude 2>/dev/null); then
          mkdir -p "\$(dirname "\$x")"
          grep -qxF "/\$f" "\$x" 2>/dev/null || echo "/\$f" >> "\$x"
        fi
        printf %s '{$content}' | base64 -d > "\$f.new"
        chmod 644 "\$f.new"
        mv -f "\$f.new" "\$f"
        echo made=yes
        SH);
    }
}
