<?php

namespace PaulBonnette\ServerKit\Setup;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;

/** The small scripts `composer server fix` runs on a server, for problems no other command puts right. */
final class ServerFixes
{
    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }

    SH;

    public static function updates(): string
    {
        return self::PRELUDE.<<<'SH'
        apt() { asroot env DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get -y -q -o DPkg::Lock::Timeout=300 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold "$@"; }
        apt update >/dev/null
        echo "step=package lists refreshed"
        apt dist-upgrade >/dev/null
        echo "step=updates installed"
        SH;
    }

    /** @param  array<string, string>  $units  unit => restart|start */
    public static function restart(array $units): string
    {
        $script = self::PRELUDE;
        foreach ($units as $unit => $verb) {
            $script .= 'asroot systemctl '.($verb === 'start' ? 'start' : 'restart').' '.escapeshellarg((string) $unit)."\n";
        }

        return $script;
    }

    public static function envMode(Server $server): string
    {
        return self::PRELUDE.self::envFile($server).'asroot chmod 640 "$f"'."\n";
    }

    /** Change or add these lines; the file keeps its owner and mode. @param  array<string, string>  $env */
    public static function setEnv(Server $server, array $env): string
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

    public static function appKey(Server $server): string
    {
        return self::PRELUDE.self::envFile($server)
            .'cd "$d" && sudo -n -u '.escapeshellarg(Provision::appUser($server)).' php artisan key:generate --force >/dev/null && sudo -n -u '.escapeshellarg(Provision::appUser($server))." php artisan config:cache >/dev/null\n";
    }

    public static function removeAppKeys(Server $server): string
    {
        $user = Provision::appUser($server);
        // Emptying the login user's own keys would lock everyone out.
        if ($user === $server->user) {
            throw new InvalidArgumentException("server-kit logs in as {$user}, the app user: run composer server user --server={$server->name} first.");
        }

        return self::PRELUDE.'u='.escapeshellarg($user)."\n".<<<'SH'
        [ "$(id -un)" != "$u" ] || { echo "error=logged in as the app user: nothing removed"; exit 1; }
        asroot truncate -s0 "$(getent passwd "$u" | cut -d: -f6)/.ssh/authorized_keys"
        SH;
    }

    /** Sets $d, the app's folder, and $f, its .env. */
    private static function envFile(Server $server): string
    {
        return 'd='.escapeshellarg((string) $server->path).'; [ -d "$d/current" ] && d="$d/current"; f="$d/.env"'."\n"
            .'asroot test -f "$f" || { echo "error=no .env at $f: deploy first"; exit 1; }'."\n";
    }
}
