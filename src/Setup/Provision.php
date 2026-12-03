<?php

namespace PaulBonnette\ServerKit\Setup;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * Shell scripts for `server:setup`. Each is safe to run again: it installs
 * what is missing and leaves what is already right. They print `step=...`
 * for progress and `error=...` on failure, and run as a non-root user with
 * passwordless sudo (or as root).
 */
final class Provision
{
    /** PHP extensions that come with php-cli / php-common (no package of their own). */
    private const BUILT_IN_EXTENSIONS = [
        'calendar', 'core', 'ctype', 'date', 'exif', 'ffi', 'fileinfo', 'filter', 'ftp', 'gettext', 'hash',
        'iconv', 'json', 'libxml', 'openssl', 'pcntl', 'pcre', 'pdo', 'phar', 'posix', 'random', 'readline',
        'reflection', 'session', 'shmop', 'sockets', 'sodium', 'spl', 'standard', 'sysvmsg', 'sysvsem',
        'sysvshm', 'tokenizer', 'zlib', 'opcache',
    ];

    /** Extension => Debian/Ubuntu package suffix (php-<suffix>) where the names differ. */
    private const EXTENSION_PACKAGES = [
        'dom' => 'xml', 'simplexml' => 'xml', 'xml' => 'xml', 'xmlreader' => 'xml', 'xmlwriter' => 'xml', 'xsl' => 'xml',
        'pdo_mysql' => 'mysql', 'mysqli' => 'mysql', 'mysqlnd' => 'mysql',
        'pdo_pgsql' => 'pgsql', 'pgsql' => 'pgsql',
        'pdo_sqlite' => 'sqlite3', 'sqlite3' => 'sqlite3',
    ];

    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }
    apt_get() {
      asroot env DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get -y -q \
        -o DPkg::Lock::Timeout=300 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold "$@"
    }

    SH;

    /** Who and where: os id/version, user, sudo, and the address this connection comes from. */
    public static function inspect(): string
    {
        return <<<'SH'
        . /etc/os-release
        echo "os=$ID"
        echo "version=$VERSION_ID"
        echo "pretty=$PRETTY_NAME"
        echo "user=$(id -un)"
        if [ "$(id -u)" = 0 ]; then echo "sudo=root"; elif sudo -n true 2>/dev/null; then echo "sudo=nopasswd"; else echo "sudo=none"; fi
        echo "client=${SSH_CONNECTION%% *}"
        echo "sshport=$(echo "$SSH_CONNECTION" | awk '{print $4}')"
        SH;
    }

    /** Updates, automatic security updates, fail2ban, time sync, cron, ufw (installed, not yet switched on). */
    public static function base(bool $upgrade = true): string
    {
        $upgradeStep = $upgrade
            ? "echo 'step=installing updates (apt dist-upgrade)'; apt_get dist-upgrade >/dev/null"
            : "echo 'step=skipped installing updates (--no-upgrade)'";

        return self::PRELUDE.<<<SH
        echo "step=refreshing package lists"
        apt_get update >/dev/null
        {$upgradeStep}

        apt_get install --no-install-recommends ca-certificates curl git unzip acl cron dbus ufw fail2ban python3-systemd unattended-upgrades >/dev/null
        asroot systemctl start dbus >/dev/null 2>&1 || true
        echo "step=base packages installed (curl, git, unzip, acl, cron, ufw, fail2ban, unattended-upgrades)"
        asroot systemctl enable --now cron >/dev/null 2>&1 || true

        # Time sync: keep whichever is already running; otherwise install chrony.
        if systemctl is-active -q chrony 2>/dev/null || systemctl is-active -q systemd-timesyncd 2>/dev/null || systemctl is-active -q ntpsec 2>/dev/null; then
          echo "step=time sync already running"
        else
          apt_get install --no-install-recommends chrony >/dev/null
          asroot systemctl enable --now chrony >/dev/null 2>&1 || true
          echo "step=time sync installed (chrony)"
        fi

        # Security updates install themselves every day.
        printf 'APT::Periodic::Update-Package-Lists "1";\\nAPT::Periodic::Unattended-Upgrade "1";\\n' | asroot tee /etc/apt/apt.conf.d/20auto-upgrades >/dev/null
        asroot systemctl enable --now apt-daily.timer apt-daily-upgrade.timer >/dev/null 2>&1 || true
        echo "step=automatic security updates on (unattended-upgrades, daily)"

        # fail2ban watches sshd through the journal: minimal servers have no /var/log/auth.log.
        printf '[sshd]\\nenabled = true\\nbackend = systemd\\n' | asroot tee /etc/fail2ban/jail.d/server-kit.local >/dev/null
        asroot systemctl enable fail2ban >/dev/null 2>&1
        asroot systemctl restart fail2ban
        echo "step=fail2ban guarding SSH"
        SH;
    }

    /** nginx, PHP-FPM with the configured extensions, Composer, optional Node, the app folder and the scheduler. */
    public static function laravel(Server $server): string
    {
        $packages = array_map(fn ($p) => escapeshellarg($p), self::phpPackages($server));
        $packageList = implode(' ', $packages);
        $node = $server->setting('standards.node') !== null
            ? "apt_get install --no-install-recommends nodejs npm >/dev/null\necho \"step=Node \$(node --version) and npm installed\""
            : '';

        $app = '';
        if ($server->path !== null) {
            $path = escapeshellarg($server->path);
            $app = <<<SH
            app={$path}
            u=\$(id -un)
            if [ "\$u" != root ]; then asroot usermod -aG www-data "\$u"; fi
            asroot install -d -m 2775 -o "\$u" -g www-data "\$app"
            echo "step=app folder \$app (owner \$u, group www-data)"
            SH;
            if ($server->setting('app.scheduler', true)) {
                $app .= "\n".<<<SH
                line="* * * * * cd {$path}/current 2>/dev/null || cd {$path}; [ -f artisan ] && php artisan schedule:run >> /dev/null 2>&1"
                if [ "\$u" != root ]; then
                  { crontab -l 2>/dev/null | grep -v 'artisan schedule:run' || true; echo "\$line"; } | crontab -
                  echo "step=Laravel scheduler runs every minute (crontab of \$u)"
                fi
                SH;
            }
        }

        return self::PRELUDE.<<<SH
        apt_get install --no-install-recommends nginx php-fpm php-cli {$packageList} >/dev/null
        asroot systemctl enable --now nginx >/dev/null 2>&1
        for unit in \$(asroot systemctl list-unit-files --no-legend 'php*-fpm.service' | awk '{print \$1}'); do asroot systemctl enable --now "\$unit" >/dev/null 2>&1; done
        if ! asroot systemctl list-units --no-legend --plain --state=active 'php*-fpm.service' | grep -q .; then echo "error=PHP-FPM did not start"; exit 1; fi
        echo "step=nginx and PHP \$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')-FPM installed (with: \$(echo {$packageList} | tr -d "'"))"

        if command -v composer >/dev/null; then
          echo "step=Composer already installed"
        else
          tmp=\$(mktemp -d)
          expected=\$(curl -fsSL https://composer.github.io/installer.sig)
          curl -fsSL https://getcomposer.org/installer -o "\$tmp/composer-setup.php"
          actual=\$(php -r "echo hash_file('sha384', '\$tmp/composer-setup.php');")
          if [ -z "\$expected" ] || [ "\$expected" != "\$actual" ]; then rm -rf "\$tmp"; echo "error=the Composer installer's checksum did not match, nothing installed"; exit 1; fi
          asroot php "\$tmp/composer-setup.php" --quiet --install-dir=/usr/local/bin --filename=composer
          rm -rf "\$tmp"
          echo "step=Composer installed (installer checksum verified)"
        fi
        {$node}
        {$app}
        SH;
    }

    /** python3 with venv and pip, git, and the project folder. */
    public static function python(Server $server): string
    {
        $dir = '';
        if ($server->path !== null) {
            $path = escapeshellarg($server->path);
            $dir = <<<SH
            if [ ! -d {$path} ]; then asroot install -d -m 755 -o "\$(id -un)" -g "\$(id -gn)" {$path}; echo "step=project folder {$server->path}"; fi
            SH;
        }

        return self::PRELUDE.<<<SH
        apt_get install --no-install-recommends python3 python3-venv python3-pip git >/dev/null
        echo "step=\$(python3 --version) with venv and pip installed"
        {$dir}
        SH;
    }

    /** Print `ufw status numbered` (ufw must be installed). */
    public static function firewallStatus(): string
    {
        return self::PRELUDE.'asroot ufw status numbered';
    }

    /** Run a list of commands (from FirewallPlan). */
    public static function commands(array $commands, string $done): string
    {
        return self::PRELUDE.implode("\n", $commands)."\necho ".escapeshellarg("step={$done}");
    }

    /** Switch the firewall off again (used when a new login fails after switching it on). */
    public static function firewallOff(): string
    {
        return self::PRELUDE."asroot ufw --force disable >/dev/null\necho 'step=firewall switched off again'";
    }

    /** @return list<string> apt packages for the configured PHP extensions */
    public static function phpPackages(Server $server): array
    {
        $packages = [];
        foreach ((array) $server->setting('standards.php.extensions', []) as $extension) {
            $extension = strtolower((string) $extension);
            if (in_array($extension, self::BUILT_IN_EXTENSIONS, true)) {
                continue;
            }
            $packages[] = 'php-'.(self::EXTENSION_PACKAGES[$extension] ?? $extension);
        }
        foreach ((array) $server->setting('standards.php_packages', []) as $package) {
            $packages[] = (string) $package;
        }

        return array_values(array_unique($packages));
    }
}
