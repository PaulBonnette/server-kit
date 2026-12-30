<?php

namespace PaulBonnette\ServerKit\Setup;

use InvalidArgumentException;

/**
 * Shell scripts for `server:user`: create a non-root user with passwordless
 * sudo and your SSH keys, then make SSH key-only with no root login.
 *
 * Every script prints `step=...` lines for progress and `error=...` on failure.
 */
final class UserSetup
{
    public const SSHD_FILE = '/etc/ssh/sshd_config.d/00-server-kit.conf';

    public const SSHD_SETTINGS = <<<'CONF'
    # Managed by server-kit: key-only SSH, no passwords, no root login.
    # This file is read before the others in sshd_config.d, so its values win.
    PasswordAuthentication no
    KbdInteractiveAuthentication no
    PermitEmptyPasswords no
    PermitRootLogin no
    PubkeyAuthentication yes
    CONF;

    /** Matches an OpenSSH public key, with any leading authorized_keys options removed. */
    private const KEY_PATTERN = '(ssh-(rsa|ed25519|dss)|ecdsa-sha2-[a-z0-9-]+|sk-[a-z0-9@.-]+) [A-Za-z0-9+/=]+( .*)?$';

    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }
    reload_ssh() { asroot systemctl reload ssh 2>/dev/null || asroot systemctl reload sshd 2>/dev/null || asroot systemctl restart ssh 2>/dev/null || asroot service ssh reload; }

    SH;

    public static function validateName(string $name): string
    {
        if (! preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $name) || $name === 'root') {
            throw new InvalidArgumentException("'{$name}' is not a usable user name (lower case letters, digits, - and _, not root).");
        }

        return $name;
    }

    public static function validateKey(string $key): string
    {
        $key = trim($key);
        if (! preg_match('~^'.self::KEY_PATTERN.'~', $key) || str_contains($key, "\n")) {
            throw new InvalidArgumentException('That is not a single OpenSSH public key (e.g. "ssh-ed25519 AAAA... you@laptop").');
        }

        return $key;
    }

    /**
     * What the connecting user is: prints user=, uid=, sudo=(root|nopasswd|password|none).
     */
    public static function inspect(): string
    {
        return <<<'SH'
        . /etc/os-release
        echo "os=$ID"
        echo "version=$VERSION_ID"
        echo "pretty=$PRETTY_NAME"
        echo "user=$(id -un)"
        echo "uid=$(id -u)"
        echo "model=$(tr -d '\0' 2>/dev/null </proc/device-tree/model)"
        echo "arch=$(dpkg --print-architecture 2>/dev/null || uname -m)"
        if [ "$(id -u)" = 0 ]; then echo "sudo=root"; elif sudo -n true 2>/dev/null; then echo "sudo=nopasswd"; else echo "sudo=none"; fi
        SH;
    }

    /** True for a Raspberry Pi: its device-tree model starts with "Raspberry Pi". */
    public static function isPi(string $model): bool
    {
        return str_starts_with(trim($model), 'Raspberry Pi');
    }

    /**
     * Create (or fix) the user. Keys installed: the ones the connecting user
     * logs in with (so the same key works), plus $extraKey if given.
     */
    public static function create(string $name, ?string $extraKey = null): string
    {
        $u = escapeshellarg(self::validateName($name));
        $pattern = escapeshellarg(self::KEY_PATTERN);
        $extra = $extraKey === null ? '' : 'printf \'%s\n\' '.escapeshellarg(self::validateKey($extraKey)).';';

        return self::PRELUDE.<<<SH
        u={$u}
        if id "\$u" >/dev/null 2>&1; then
          echo "step=user \$u already exists"
        else
          # A group with the same name may exist already (e.g. 'admin' on older Ubuntu): use it.
          if getent group "\$u" >/dev/null; then asroot useradd --create-home --shell /bin/bash -g "\$u" "\$u"
          else asroot useradd --create-home --shell /bin/bash "\$u"; fi
          # '*' = no password at all (not "locked"), so key logins work and password logins can't.
          asroot usermod -p '*' "\$u"
          echo "step=created user \$u (no password: key login only)"
        fi

        asroot usermod -aG sudo "\$u"
        echo "step=\$u is in the sudo group"

        f="/etc/sudoers.d/90-server-kit-\$u"
        printf '%s ALL=(ALL) NOPASSWD:ALL\\n' "\$u" | asroot tee "\$f.tmp" >/dev/null
        asroot chmod 0440 "\$f.tmp"
        if asroot visudo -cf "\$f.tmp" >/dev/null; then
          asroot mv "\$f.tmp" "\$f"
          echo "step=passwordless sudo for \$u (\$f)"
        else
          asroot rm -f "\$f.tmp"; echo "error=the sudoers rule did not pass visudo, nothing was changed in sudoers"; exit 1
        fi

        home=\$(getent passwd "\$u" | cut -d: -f6)
        group=\$(id -gn "\$u")
        asroot install -d -m 700 -o "\$u" -g "\$group" "\$home/.ssh"
        keys=\$( { asroot cat "\$home/.ssh/authorized_keys" 2>/dev/null || true; cat "\$HOME/.ssh/authorized_keys" 2>/dev/null || true; {$extra} } | grep -oE {$pattern} | sort -u )
        if [ -z "\$keys" ]; then echo "error=no SSH public keys found to install for \$u"; exit 1; fi
        printf '%s\\n' "\$keys" | asroot tee "\$home/.ssh/authorized_keys" >/dev/null
        asroot chown "\$u:\$group" "\$home/.ssh/authorized_keys"
        asroot chmod 600 "\$home/.ssh/authorized_keys"
        echo "step=\$(printf '%s\\n' "\$keys" | grep -c .) SSH key(s) installed for \$u"
        SH;
    }

    /** Run as the new user, over a fresh connection: prints user= and sudo=(ok|no). */
    public static function verify(): string
    {
        return 'echo "user=$(id -un)"; if sudo -n true 2>/dev/null; then echo "sudo=ok"; else echo "sudo=no"; fi';
    }

    /**
     * Key-only SSH with no root login, via a drop-in file that is checked with `sshd -t` before reloading.
     *
     * @param  list<string>  $deny  users who may no longer log in over SSH at all (a Pi's first user)
     */
    public static function lockdown(array $deny = []): string
    {
        $file = self::SSHD_FILE;
        $denyLine = $deny === [] ? '' : 'DenyUsers '.implode(' ', array_map(self::validateName(...), $deny))."\n";
        $settings = escapeshellarg(self::SSHD_SETTINGS."\n".$denyLine);

        return self::PRELUDE.<<<SH
        f={$file}
        if ! asroot grep -qiE '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config\\.d/\\*\\.conf' /etc/ssh/sshd_config; then
          echo "error=/etc/ssh/sshd_config does not read sshd_config.d/*.conf, so a drop-in file would be ignored"; exit 1
        fi
        if [ -f "\$f" ]; then asroot cp -p "\$f" "\$f.server-kit-backup"; fi
        printf '%s' {$settings} | asroot tee "\$f" >/dev/null
        asroot chmod 644 "\$f"
        if ! out=\$(asroot sshd -t 2>&1); then
          if [ -f "\$f.server-kit-backup" ]; then asroot mv "\$f.server-kit-backup" "\$f"; else asroot rm -f "\$f"; fi
          echo "error=sshd rejected the new settings, nothing changed: \$out"; exit 1
        fi
        reload_ssh
        echo "step=SSH is now key-only, with no root login (\$f)"
        SH;
    }

    /**
     * Run with `sudo bash -c`, typing the password once: lets $user use sudo without a password, so
     * server-kit (which runs `sudo -n`) can set the server up. The file's name is not 90-server-kit-*,
     * so retire() removes it again when it takes the first Pi login's sudo away.
     */
    public static function bootstrapSudo(string $user): string
    {
        $u = self::validateName($user);
        $file = '/etc/sudoers.d/010_server-kit-bootstrap-'.$u;

        return "f={$file}; echo '{$u} ALL=(ALL) NOPASSWD:ALL' > \"\$f\" && chmod 440 \"\$f\" && visudo -cf \"\$f\" >/dev/null || { rm -f \"\$f\"; exit 1; }";
    }

    /**
     * Retire a Raspberry Pi's first login ("pi", or whatever Raspberry Pi Imager made): no password,
     * no sudo. The account stays, so a program can still run as it, but nobody logs in as it.
     * Run it last, as a user that is not $old: it takes $old's sudo away.
     */
    public static function retire(string $old): string
    {
        $u = escapeshellarg(self::validateName($old));

        return self::PRELUDE.<<<SH
        u={$u}
        asroot passwd -l "\$u" >/dev/null 2>&1 || true
        for g in sudo adm; do if id -nG "\$u" | tr ' ' '\n' | grep -qx "\$g"; then asroot gpasswd -d "\$u" "\$g" >/dev/null 2>&1 || true; fi; done
        # Raspberry Pi OS gives its first user passwordless sudo in a file of its own.
        for f in /etc/sudoers.d/*; do
          [ -f "\$f" ] || continue
          case "\$f" in /etc/sudoers.d/90-server-kit-*) continue;; esac
          if asroot grep -qE "^[[:space:]]*\$u[[:space:]]" "\$f" 2>/dev/null; then asroot rm -f "\$f"; echo "step=removed \$u's sudo rule (\$f)"; fi
        done
        echo "step=\$u: password locked, no sudo, no SSH login (the account itself stays)"
        SH;
    }

    /** Undo lockdown(): put back the previous drop-in (or remove ours) and reload. */
    public static function revert(): string
    {
        $file = self::SSHD_FILE;

        return self::PRELUDE.<<<SH
        f={$file}
        if [ -f "\$f.server-kit-backup" ]; then asroot mv "\$f.server-kit-backup" "\$f"; else asroot rm -f "\$f"; fi
        reload_ssh
        echo "step=SSH settings put back as they were"
        SH;
    }

    /** Effective settings after lockdown: prints sshd -T lines for the keys that matter. */
    public static function effective(): string
    {
        return self::PRELUDE."asroot sshd -T | grep -iE '^(passwordauthentication|kbdinteractiveauthentication|permitemptypasswords|permitrootlogin) '";
    }

    /** step=/error= lines from a script's output. */
    public static function messages(string $output): array
    {
        $steps = [];
        $errors = [];
        foreach (preg_split('/\R/', $output) as $line) {
            if (str_starts_with($line, 'step=')) {
                $steps[] = substr($line, 5);
            } elseif (str_starts_with($line, 'error=')) {
                $errors[] = substr($line, 6);
            }
        }

        return ['steps' => $steps, 'errors' => $errors];
    }
}
