<?php

namespace PaulBonnette\ServerKit\Setup;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Keeping a way in: the login user's SSH keys, testing logins, and what to
 * do when SSH doesn't work at all.
 */
final class Access
{
    /** Read a public key file (.pub) from this computer. */
    public static function readPublicKey(string $file): string
    {
        $file = self::expandHome($file);
        if (! str_ends_with($file, '.pub')) {
            throw new InvalidArgumentException('Give the public key file (ending in .pub), never the private key.');
        }
        if (! is_readable($file)) {
            throw new InvalidArgumentException("Can't read the key file {$file}.");
        }

        return UserSetup::validateKey((string) file_get_contents($file));
    }

    /**
     * The public key a login would use: the server's own identity (.pub next to it), else the first
     * default key this computer has. Null when there is none.
     */
    public static function defaultPublicKeyFile(?string $identity = null): ?string
    {
        $candidates = $identity !== null && $identity !== ''
            ? [self::expandHome($identity).'.pub']
            : array_map(fn ($name) => self::expandHome("~/.ssh/{$name}.pub"), ['id_ed25519', 'id_ecdsa', 'id_rsa']);

        foreach ($candidates as $file) {
            if (is_readable($file)) {
                return $file;
            }
        }

        return null;
    }

    /** True when this is WSL: Windows' own ssh.exe is then a second way in, with the Windows keys. */
    public static function onWsl(?string $version = null): bool
    {
        $version ??= is_readable('/proc/version') ? (string) file_get_contents('/proc/version') : '';

        return stripos($version, 'microsoft') !== false;
    }

    /** Which methods a "Permission denied (...)" error says can still work, e.g. ['publickey', 'password']. */
    public static function methodsLeft(string $stderr): array
    {
        return preg_match('/Permission denied \(([^)]*)\)/', $stderr, $m) ? array_map('trim', explode(',', $m[1])) : [];
    }

    /** The login user's keys: one `key=<bits> <fingerprint> <comment> (<type>)` line each. */
    public static function listKeys(): string
    {
        return <<<'SH'
        f="$HOME/.ssh/authorized_keys"
        echo "user=$(id -un)"
        if [ ! -s "$f" ]; then echo "count=0"; exit 0; fi
        echo "count=$(grep -vE '^[[:space:]]*(#|$)' "$f" | grep -cE '(^|[[:space:]])(ssh-(rsa|ed25519|dss)|ecdsa-sha2-|sk-)')"
        if command -v ssh-keygen >/dev/null; then
          ssh-keygen -lf "$f" 2>/dev/null | sed 's/^/key=/'
        fi
        SH;
    }

    /** Add a public key for the login user, unless it is already there. */
    public static function addKey(string $key): string
    {
        $key = escapeshellarg(UserSetup::validateKey($key));

        return <<<SH
        set -e
        key={$key}
        body=\$(printf '%s' "\$key" | awk '{print \$2}')
        f="\$HOME/.ssh/authorized_keys"
        mkdir -p "\$HOME/.ssh"; chmod 700 "\$HOME/.ssh"; touch "\$f"; chmod 600 "\$f"
        if grep -qF -- "\$body" "\$f"; then
          echo "step=that key is already installed for \$(id -un)"
        else
          if [ -s "\$f" ] && [ -n "\$(tail -c1 "\$f")" ]; then echo >> "\$f"; fi
          printf '%s\\n' "\$key" >> "\$f"
          echo "step=key added for \$(id -un) (\$(grep -cE '(ssh-|ecdsa-|sk-)' "\$f") keys now)"
        fi
        SH;
    }

    /** Who logged in, and whether sudo works without a password. */
    public static function whoami(): string
    {
        return <<<'SH'
        echo "user=$(id -un)"
        if [ "$(id -u)" = 0 ] || sudo -n true 2>/dev/null; then echo "sudo=ok"; else echo "sudo=no"; fi
        SH;
    }

    /** The command to type to log in by hand. */
    public static function manualLogin(Server $server): string
    {
        $parts = ['ssh'];
        if ($server->port !== 22) {
            $parts[] = '-p '.$server->port;
        }
        if ($server->identity) {
            $parts[] = '-i '.$server->identity;
        }
        $parts[] = $server->destination();

        return implode(' ', $parts);
    }

    /** @return list<string> the short version shown after setup and user: the one thing to do now, and where the rest is */
    public static function recoveryShort(Server $server): array
    {
        return [
            'Add a backup key now, in case SSH ever stops letting you in:',
            '  composer server key --server='.$server->name.' --add=~/.ssh/backup_ed25519.pub   (keep its private half somewhere that is not this computer)',
            'If you are already locked out: README, "If SSH stops letting you in" (vendor/paulbonnette/server-kit/README.md).',
        ];
    }

    /** @return list<string> what to do if SSH doesn't let you in at all */
    public static function recovery(Server $server): array
    {
        $console = $server->app === 'python'
            ? 'Raspberry Pi: put the SD card in another computer and add your key to the admin user\'s ~/.ssh/authorized_keys. A keyboard and screen can\'t log in: setup locks the first user\'s password and the admin user has none.'
            : "Cloud server: use your provider's web console. On DigitalOcean that's the Recovery Console: it doesn't go through SSH or the firewall (the Droplet Console does, so the firewall can block it). It needs a password: set root's first with the droplet's Reset root password.";

        return [
            'If SSH ever stops letting you in:',
            '  • another key: add a backup key now (composer server key --server='.$server->name.' --add=~/.ssh/backup_ed25519.pub)',
            '    and keep its private half somewhere safe that is not this computer',
            '  • '.$console,
            '  • your address changed (SSH only from SERVER_KIT_SSH_FROM): from the console, sudo ufw allow from <new IP> to any port 22 proto tcp,',
            '    then put the new address in SERVER_KIT_SSH_FROM in .env',
            '  • check your way in regularly: composer server access --server='.$server->name,
        ];
    }

    public static function expandHome(string $path): string
    {
        if (str_starts_with($path, '~/')) {
            return (getenv('HOME') ?: ($_SERVER['HOME'] ?? '')).substr($path, 1);
        }

        return $path;
    }
}
