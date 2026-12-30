<?php

namespace PaulBonnette\ServerKit\Setup;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Turn a login off or on again (`user --disable=ubuntu`), such as the one a cloud server comes with. The account, its
 * files and its keys stay: it expires and gets no shell, so neither a key nor a password lets anyone in.
 */
final class Account
{
    private const NOLOGIN = '/usr/sbin/nologin';

    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }
    field() { asroot awk -F: -v u="$u" -v n="$2" '$1 == u {print $n}' "$1"; }
    today=$(( $(date +%s) / 86400 ))
    is_off() {
      e=$(field /etc/shadow 8)
      [ -n "$e" ] && [ "$e" -le "$today" ] && case "$(field /etc/passwd 7)" in *nologin|*/false) true;; *) false;; esac
    }

    SH;

    public static function validateName(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/i', $name) !== 1) {
            throw new InvalidArgumentException("'{$name}' is not a user name (letters, digits, . - and _).");
        }

        return $name;
    }

    /** Reads who it is and what would notice: me=, found=, uid=, off=, keys=, password=, sudo=, owner= (of the app), made=, last= (login), since= (start of the log), runs=, cron=. */
    public static function read(string $name, ?string $path): string
    {
        $u = escapeshellarg(self::validateName($name));
        $path = escapeshellarg((string) $path);

        return "u={$u}\npath={$path}\n".self::PRELUDE.<<<'SH'
        echo "me=$(id -un)"
        uid=$(field /etc/passwd 3)
        if [ -z "$uid" ]; then echo "found=no"; exit 0; fi
        echo "found=yes"
        echo "uid=$uid"
        if is_off; then echo "off=yes"; else echo "off=no"; fi
        home=$(field /etc/passwd 6)
        echo "keys=$(asroot cat "$home/.ssh/authorized_keys" "$home/.ssh/authorized_keys2" 2>/dev/null | grep -cE '(^|[[:space:]])(ssh-(rsa|ed25519|dss)|ecdsa-sha2-|sk-)' || true)"
        case "$(field /etc/shadow 2)" in '$'*) echo "password=yes";; esac
        if id -nG "$u" | tr ' ' '\n' | grep -qxE 'sudo|admin|wheel|docker|lxd'; then echo "sudo=yes"; else
          case "$(asroot sudo -l -U "$u" 2>/dev/null || true)" in *"may run the following"*) echo "sudo=yes";; esac; fi
        [ -z "$path" ] || echo "owner=$(asroot stat -c %U "$path" 2>/dev/null || true)"
        echo "made=$(asroot stat -c %W "$home" 2>/dev/null || true)"
        name=$(printf '%s' "$u" | sed 's/\./\\./g')
        echo "last=$(asroot timeout 20 journalctl -q -t sshd -t sshd-session -o short-unix -r -n 1 -g "Accepted [a-z/-]+ for $name from" 2>/dev/null | head -1 | cut -d. -f1 || true)"
        echo "since=$(asroot journalctl -q -o short-unix 2>/dev/null | head -1 | cut -d. -f1 || true)"
        echo "runs=$(ps -u "$u" -o comm= 2>/dev/null | sort -u | head -5 | tr '\n' ' ' || true)"
        own=$(asroot crontab -l -u "$u" 2>/dev/null | grep -vE '^[[:space:]]*(#|$|[A-Za-z_]+[[:space:]]*=)' | grep -c . || true)
        system=$(asroot cat /etc/crontab /etc/cron.d/* 2>/dev/null | awk -v u="$u" '!/^[[:space:]]*#/ && ($6 == u || ($1 ~ /^@/ && $2 == u))' | grep -c . || true)
        echo "cron=$(( own + system ))"
        SH;
    }

    /**
     * Why this login can't be turned off (or on) with server-kit, or null.
     *
     * @param  array<string, string>  $account  what read() says
     */
    public static function refusal(Server $server, string $name, array $account, bool $disable): ?string
    {
        if ($name === 'root') {
            return "root stays: the system needs it. Its SSH login is turned off by: composer server user --server={$server->name}";
        }
        if (($account['found'] ?? '') !== 'yes') {
            return "There is no user {$name} on {$server->name}. See who can log in: composer server health --server={$server->name} --check=accounts --details";
        }
        $app = $server->app === 'laravel' && $name === Provision::appUser($server);
        if ($disable && in_array($name, [$account['me'] ?? '', $server->user], true)) {
            return "server-kit logs in as {$name}: without it you couldn't get into {$server->name} any more.";
        }
        if ($disable && $name === (string) $server->setting('security.user', 'admin')) {
            return "{$name} is the admin user of {$server->name} (security.user in config/server-kit.php): it is your way in.";
        }
        if ($app || $name === ($account['owner'] ?? '')) {
            return "Your app on {$server->name} runs as {$name}, or its files belong to {$name}: changing it could stop the site.";
        }
        $uid = (int) ($account['uid'] ?? 0);
        if ($uid < 1000 || $uid >= 60000) {
            return "{$name} belongs to the system or a program (user number {$uid}), not to a person: that program could stop working.";
        }
        if ($disable && in_array($name, array_map(strval(...), (array) $server->setting('security.logins', [])), true)) {
            return "{$name} is in security.logins in config/server-kit.php, the logins that belong there. Take it off that list first.";
        }

        return null;
    }

    /** Remembers the shell and end date it had, for enable(). */
    public static function disable(string $name): string
    {
        $u = escapeshellarg(self::validateName($name));
        [$file, $nologin] = [self::file($name), self::NOLOGIN];

        return "u={$u}\n".self::PRELUDE.<<<SH
        end=\$(field /etc/shadow 8)
        if [ -n "\$end" ] && [ "\$end" -le "\$today" ]; then end=; fi
        asroot install -d -m 755 /var/lib/server-kit
        printf 'shell=%s\\nend=%s\\n' "\$(field /etc/passwd 7)" "\$end" | asroot tee {$file} >/dev/null
        asroot usermod --expiredate 1 --shell {$nologin} "\$u"
        if ! is_off; then echo "error=\$u can still log in: the change didn't hold"; exit 1; fi
        echo "step=\$u is off: no key and no password lets anyone in (the account and its files stay)"
        SH;
    }

    public static function enable(string $name): string
    {
        $u = escapeshellarg(self::validateName($name));
        $file = self::file($name);

        return "u={$u}\n".self::PRELUDE.<<<SH
        shell=\$(asroot cat {$file} 2>/dev/null | sed -n 's/^shell=//p')
        end=\$(asroot cat {$file} 2>/dev/null | sed -n 's/^end=//p')
        case "\$shell" in ''|*nologin|*/false) shell=/bin/bash;; esac
        asroot usermod --expiredate "\$end" --shell "\$shell" "\$u"
        asroot rm -f {$file}
        if is_off; then echo "error=\$u is still off: the change didn't hold"; exit 1; fi
        echo "step=\$u is on again, with the keys it had"
        SH;
    }

    private static function file(string $name): string
    {
        return "/var/lib/server-kit/disabled-{$name}";
    }
}
