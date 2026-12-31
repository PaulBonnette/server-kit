<?php

namespace PaulBonnette\ServerKit\Health;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * Which queue workers and scheduler lines on a server are this app's. With one app on the server all of them are, however
 * they were started. With more apps, those that run in this app's folder or name it: another site's must not hide that
 * this one's have stopped.
 */
final class AppProcesses
{
    /** Shell: `ours PATTERN` prints the process ids of this app's programs whose command matches it (as pgrep -f). */
    public static function script(Server $server): string
    {
        $alone = self::alone($server) ? 'yes' : '';
        $path = escapeshellarg((string) $server->path);

        return <<<SH
        ours() {
          _d=\$(asroot readlink -f {$path} 2>/dev/null || echo {$path})
          for _p in \$(pgrep -f "\$1" 2>/dev/null); do
            if [ -n '{$alone}' ]; then echo "\$_p"; continue; fi
            case "\$(asroot readlink -f "/proc/\$_p/cwd" 2>/dev/null)/" in "\$_d"/*) echo "\$_p"; continue ;; esac
            if tr '\\0' ' ' 2>/dev/null < "/proc/\$_p/cmdline" | grep -qF -e "\$_d/" -e {$path}/; then echo "\$_p"; fi
          done
        }

        SH;
    }

    /** Shell: a filter that leaves only the lines that name this app's folder (all of them when it is the only app). */
    public static function lines(Server $server): string
    {
        // Not /var/www/shop-new when this is /var/www/shop.
        return self::alone($server) ? 'cat' : 'grep -E '.escapeshellarg(preg_quote((string) $server->path).'([^A-Za-z0-9._-]|$)');
    }

    private static function alone(Server $server): bool
    {
        return $server->path === null || ! $server->setting('shares_server', false);
    }
}
