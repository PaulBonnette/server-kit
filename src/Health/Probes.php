<?php

namespace PaulBonnette\ServerKit\Health;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\BasicAuth;

/**
 * The addresses attackers ask every site for: private files, forgotten backups, open tools.
 * One list, three uses: `exposed` asks the site for each and fails when one is served,
 * `leaked-credentials` and the daily stats count who asks for them.
 *
 * STANDARD ships with server-kit. A project adds its own, or takes one out, in
 * config/server-kit-probes.json (`composer server probes` writes it): {"/api/config": "evil"}.
 * Nothing gets on either list by itself: attackers choose what they ask for, so a person decides.
 */
final class Probes
{
    /** How exposed names itself, so its own requests aren't counted as an attack. */
    public const AGENT = 'server-kit exposed (+https://github.com/PaulBonnette/server-kit)';

    private const ENV = '/^[A-Z][A-Z0-9_]*=/m';

    private const SQL = '/(CREATE TABLE|INSERT INTO|-- MySQL dump|-- MariaDB dump|PostgreSQL database dump)/';

    private const ZIP = "/^PK\x03\x04/";

    /**
     * path => what the real file looks like. null = served when it answers 200 on a site that
     * answers 404 for an address that can't exist. Addresses below one count too (/telescope/requests).
     */
    public const STANDARD = [
        // the app's settings, and the copies editors and quick cp's leave
        '/.env' => self::ENV,
        '/.env.backup' => self::ENV,
        '/.env.bak' => self::ENV,
        '/.env.old' => self::ENV,
        '/.env.save' => self::ENV,
        '/.env~' => self::ENV,
        '/.env.local' => self::ENV,
        '/.env.production' => self::ENV,
        // and the ones editors leave: vim, nano, Kate, Emacs, and the backup of most
        '/.env.swp' => '/^b0VIM/',
        '/.env.swo' => '/^b0VIM/',
        '/.env.swn' => '/^b0VIM/',
        '/..env.un~' => '/^Vim.UnDo/s',
        '/.env.save.1' => self::ENV,
        '/..env.kate-swp' => null,
        '/#.env#' => self::ENV,
        '/config.php.bak' => null,
        '/wp-config.php.bak' => null,
        // the code's history
        '/.git' => null,
        '/.git/config' => '/^\[core\]/m',
        '/.git/HEAD' => '/^ref: refs\//',
        // the data: SQLite is a file in the app, and dumps and archives get left around
        '/database/database.sqlite' => "/^SQLite format 3\x00/",
        '/backup.sql' => self::SQL,
        '/dump.sql' => self::SQL,
        '/database.sql' => self::SQL,
        '/backup.zip' => self::ZIP,
        '/site.zip' => self::ZIP,
        // passwords and tokens
        '/auth.json' => '/"(github-oauth|gitlab-token|http-basic|bearer)"\s*:/',
        '/.vscode/sftp.json' => '/"(password|passphrase|privateKeyPath)"\s*:/',
        '/.aws/credentials' => '/aws_access_key_id/i',
        '/.ssh' => null,
        '/.htpasswd' => '/^[^:\s<]+:\S+$/m',
        // logs, versions and the server's setup
        '/storage/logs/laravel.log' => '/^\[\d{4}-\d\d-\d\d[ T][\d:]+\S*\] \w+\.[A-Z]+:/m',
        '/composer.json' => '/"require"\s*:/',
        '/composer.lock' => '/"packages"\s*:\s*\[/',
        '/phpinfo.php' => '/phpinfo\(\)|PHP Version \d/',
        '/info.php' => '/phpinfo\(\)|PHP Version \d/',
        '/server-status' => '/Apache Server Status/i',
        // Laravel's tools that must not be open in production
        '/_ignition/health-check' => '/"can_execute_commands"/',
        '/_debugbar/open' => '/"utime"\s*:/',
        '/telescope' => '/<title>[^<]*Telescope/i',
        '/horizon' => '/<title>[^<]*Horizon/i',
        '/log-viewer' => '/<title>[^<]*Log Viewer/i',
        // other people's software, asked for everywhere
        '/wp-login.php' => '/<form[^>]*wp-login\.php/i',
        '/xmlrpc.php' => '/XML-RPC server accepts POST/i',
    ];

    /** @return array<string, ?string> the list for this server: the standard one with the project's decisions */
    public static function for(Server $server): array
    {
        $list = self::STANDARD;
        foreach (self::decisions($server) as $path => $verdict) {
            if ($verdict === 'harmless') {
                unset($list[$path]);
            } else {
                $list[$path] ??= null;
            }
        }

        return $list;
    }

    /** The project's file; for a server listed from another project's folder, that project's. */
    public static function file(Server $server): string
    {
        $home = (string) $server->setting('home', '');

        return ($home !== '' && is_dir("{$home}/config") ? $home : Project::path()).'/config/server-kit-probes.json';
    }

    /** @return array<string, string> path => evil|harmless, as this project decided */
    public static function decisions(Server $server): array
    {
        $file = self::file($server);
        if (! is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (! is_array($data)) {
            throw new InvalidArgumentException("config/server-kit-probes.json isn't valid JSON: correct it, or delete it and run composer server probes again.");
        }
        foreach ($data as $path => $verdict) {
            if (($problem = self::problem((string) $path)) !== null || ! in_array($verdict, ['evil', 'harmless'], true)) {
                throw new InvalidArgumentException('config/server-kit-probes.json: '.($problem ?? "{$path} must be \"evil\" or \"harmless\"").'.');
            }
        }

        return $data;
    }

    /** @param  array<string, string>  $new  path => evil|harmless */
    public static function decide(Server $server, array $new): void
    {
        $all = $new + self::decisions($server);
        ksort($all);
        $file = self::file($server);
        if (@file_put_contents($file, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n") === false) {
            throw new InvalidArgumentException("Couldn't write {$file}: check you may write there.");
        }
    }

    /** What is wrong with an address for the list, or null. */
    public static function problem(string $path): ?string
    {
        return match (true) {
            preg_match('~^/[!-;=\x3f-\x7e]+$~', $path) !== 1 => "'{$path}' isn't an address on the site: it starts with / and has more after it (/api/config)",
            str_contains($path, '?') || str_contains(str_replace('#.env#', '', $path), '#') => "'{$path}': leave out the ? or # and what follows it",
            str_ends_with($path, '/') => "'{$path}': leave out the / at the end",
            default => null,
        };
    }

    /**
     * Ask the site for these addresses, as a stranger would.
     *
     * @param  list<string>  $paths
     * @return array{open: list<string>, gone: list<string>, silent: int, error: ?string}
     *                                                                                    open = served now; gone = answers 404 or 410 now; silent = no answer
     */
    public static function ask(Server $server, array $paths): array
    {
        $list = self::for($server);
        $control = '/server-kit-'.bin2hex(random_bytes(8));   // can't exist: how the site answers for nothing
        $asked = [$control, ...$paths];
        $answers = [];
        foreach (array_chunk($asked, 30) as $batch) {
            $answers += Http::pool(fn (Pool $pool) => array_map(
                fn (string $path) => BasicAuth::apply($pool->as($path), $server)->withUserAgent(self::AGENT)->timeout(8)->withoutRedirecting()
                    ->withHeaders(['Range' => 'bytes=0-65535'])   // the start is enough to tell
                    ->get(rtrim((string) $server->url, '/').str_replace('#', '%23', $path)),
                $batch,
            ));
        }
        $nothing = $answers[$control] ?? null;
        $tells = $nothing instanceof Response && in_array($nothing->status(), [404, 410], true);

        $open = $gone = [];
        $silent = 0;
        $error = null;
        foreach ($paths as $path) {
            $answer = $answers[$path] ?? null;
            if (! $answer instanceof Response) {
                $silent++;
                $error ??= $answer instanceof \Throwable ? strtok($answer->getMessage(), "\n") : null;

                continue;
            }
            $looksLike = $list[self::match($path, $list) ?? ''] ?? null;
            if (in_array($answer->status(), [200, 206], true)) {
                if ($looksLike !== null ? preg_match($looksLike, $answer->body()) === 1 : $tells) {
                    $open[] = $path;
                }
            } elseif (in_array($answer->status(), [404, 410], true)) {
                $gone[] = $path;
            }
        }

        return ['open' => $open, 'gone' => $gone, 'silent' => $silent, 'error' => $error];
    }

    /** The entry of the list this address is, or is below; null when it is on neither. */
    public static function match(string $path, array $list): ?string
    {
        for ($at = rtrim((string) preg_replace('~/+~', '/', rawurldecode($path)), '/'); $at !== ''; $at = substr($at, 0, (int) strrpos($at, '/'))) {
            if (array_key_exists($at, $list)) {
                return $at;
            }
        }

        return null;
    }

    /** The list as a shell argument for the scripts that read the log. */
    public static function argument(Server $server): string
    {
        return escapeshellarg(self::json($server));
    }

    public static function json(?Server $server = null): string
    {
        return (string) json_encode(array_keys($server === null ? self::STANDARD : self::for($server)), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Python for those scripts (json, re, sys and EVIL = a set of paths must be there):
     * path_of(uri), evil(path), and shown(path), which is safe to print in a terminal.
     */
    public const PYTHON = <<<'PY'
from urllib.parse import urlsplit, unquote
def path_of(uri):
    if uri[:4].lower() == 'http':
        uri = urlsplit(uri).path
    return re.sub(r'/+', '/', re.split(r'[?#]', uri)[0]) or '/'
def evil(path):
    p = re.sub(r'/+', '/', unquote(path)).rstrip('/')
    while p:
        if p in EVIL:
            return p
        p = p.rpartition('/')[0]
    return None
def shown(path):
    return re.sub(r'[^!-;=?-~]', '?', path)[:200]
PY;
}
