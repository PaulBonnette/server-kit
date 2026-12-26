<?php

namespace PaulBonnette\ServerKit\Setup;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;

/** Writes values to the app's .env on a server (used by composer server backups --offsite). */
final class ServerEnv
{
    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }

    SH;

    /** Change or add these lines; the file keeps its owner and mode. @param  array<string, string>  $env */
    public static function set(Server $server, array $env): string
    {
        $script = self::PRELUDE.self::envFile($server);
        foreach ($env as $key => $value) {
            if (! preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $key) || preg_match('/[\r\n\0]/', $value)) {
                throw new InvalidArgumentException("Can't write {$key} to .env: fix app.env in config/server-kit.php (a KEY in capitals, a value on one line).");
            }
            $line = $key.'='.(preg_match('~^[A-Za-z0-9_./:@-]*$~', $value) ? $value : '"'.addcslashes($value, '"\\$').'"');
            $script .= 'asroot env KEY='.escapeshellarg((string) $key).' LINE='.escapeshellarg($line).' bash -c '.escapeshellarg(<<<'SH'
            set -e
            t=$(mktemp); trap 'rm -f "$t"' EXIT
            awk 'index($0, ENVIRON["KEY"] "=") == 1 { if (!done) print ENVIRON["LINE"]; done = 1; next } { print } END { if (!done) print ENVIRON["LINE"] }' "$1" > "$t"
            cat "$t" > "$1"
            SH).' _ "$f"'."\n";
            $script .= 'echo '.escapeshellarg("step={$key} set")."\n";
        }

        return $script;
    }

    /** Sets $d, the app's folder, and $f, its .env. */
    private static function envFile(Server $server): string
    {
        return 'd='.escapeshellarg((string) $server->path).'; [ -d "$d/current" ] && d="$d/current"; f="$d/.env"'."\n"
            .'asroot test -f "$f" || { echo "error=no .env at $f: deploy first"; exit 1; }'."\n";
    }
}
