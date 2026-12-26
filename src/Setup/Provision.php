<?php

namespace PaulBonnette\ServerKit\Setup;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Servers\Dns;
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
        'pdo_mysql' => 'mysql', 'mysqli' => 'mysql', 'mysqlnd' => 'mysql', 'pdo_odbc' => 'odbc',
        'pdo_pgsql' => 'pgsql', 'pgsql' => 'pgsql',
        'pdo_sqlite' => 'sqlite3', 'sqlite3' => 'sqlite3',
    ];

    /**
     * DNS providers Caddy can get certificates through (SERVER_KIT_n_DNS): the plugin to build in, and the
     * variable its token is given to Caddy in.
     */
    public const DNS_PROVIDERS = [
        'cloudflare' => ['name' => 'Cloudflare', 'module' => 'dns.providers.cloudflare', 'package' => 'github.com/caddy-dns/cloudflare', 'variable' => 'CLOUDFLARE_API_TOKEN',
            // nginx has no plugins: certbot makes the certificate, with this package, this option prefix and this line in its credentials file.
            'certbot_package' => 'python3-certbot-dns-cloudflare', 'certbot_option' => 'dns-cloudflare', 'certbot_key' => 'dns_cloudflare_api_token'],
    ];

    /** Manual DNS (SERVER_KIT_n_DNS=manual): where `composer server certificate` puts the certificate and key Caddy serves. */
    public const MANUAL_CERTS = '/etc/caddy/certs';

    /** Where the token is kept on the server: readable only by root and Caddy. */
    public const DNS_TOKEN_FILE = '/etc/caddy/dns.env';

    /** nginx's token file for a provider: certbot reads it as root, so only root may. */
    public static function certbotCredentials(string $provider): string
    {
        return "/etc/letsencrypt/server-kit-{$provider}.ini";
    }

    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }
    apt_get() {
      asroot env DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get -y -q \
        -o DPkg::Lock::Timeout=300 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold "$@"
    }

    SH;

    /** The start every setup script has: stop on an error, `asroot` and `apt_get`. */
    public static function prelude(): string
    {
        return self::PRELUDE;
    }

    /** Who and where: os id/version, user, sudo, and the address this connection comes from. */
    public static function inspect(): string
    {
        return <<<'SH'
        . /etc/os-release
        echo "os=$ID"
        echo "version=$VERSION_ID"
        echo "pretty=$PRETTY_NAME"
        echo "user=$(id -un)"
        echo "model=$(tr -d '\0' 2>/dev/null </proc/device-tree/model)"
        echo "arch=$(dpkg --print-architecture 2>/dev/null || uname -m)"
        if [ "$(id -u)" = 0 ]; then echo "sudo=root"; elif sudo -n true 2>/dev/null; then echo "sudo=nopasswd"; else echo "sudo=none"; fi
        echo "client=${SSH_CONNECTION%% *}"
        echo "sshport=$(echo "$SSH_CONNECTION" | awk '{print $4}')"
        SH;
    }

    /**
     * What is on the server now, read only (base=yes|no, app=yes|no, firewall=yes|no), so setup offers
     * "leave as is" only for what is there. Defines asroot, which LoginAlerts::status() after it needs.
     */
    public static function state(Server $server): string
    {
        $dir = $server->app === 'python' ? PythonDeploy::path($server) : (string) $server->path;
        $folder = $dir !== '' ? '[ -d '.escapeshellarg($dir).' ]' : 'true';
        $app = match ($server->app) {
            'laravel' => "command -v composer >/dev/null 2>&1 && ls /usr/sbin/php-fpm* >/dev/null 2>&1 && {$folder}",
            'python' => "command -v python3 >/dev/null 2>&1 && {$folder}",
            default => 'false',
        };

        return <<<SH
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        if dpkg -s ufw fail2ban unattended-upgrades >/dev/null 2>&1; then echo base=yes; else echo base=no; fi
        if {$app}; then echo app=yes; else echo app=no; fi
        if asroot ufw status 2>/dev/null | grep -q '^Status: active'; then echo firewall=yes; else echo firewall=no; fi
        SH;
    }

    /**
     * Updates, automatic security updates, fail2ban, time sync, cron, ufw (installed,
     * not yet switched on). fail2ban's sshd jail never bans $neverBan (your own
     * addresses, firewall source 'admin'), so a test or a typo can't lock you out;
     * failed-login alerts still fire for them.
     *
     * @param  list<string>  $neverBan  IP addresses or ranges
     */
    public static function base(bool $upgrade = true, array $neverBan = []): string
    {
        $ignore = implode(' ', ['127.0.0.1/8', '::1', ...array_values(array_filter($neverBan, fn ($a) => is_string($a) && preg_match('~^[0-9A-Fa-f.:]+(/\d{1,3})?$~', $a)))]);
        $jail = escapeshellarg("# Written by server-kit (setup): changes here are replaced.\n[sshd]\nenabled = true\nbackend = systemd\n# Your own addresses (SERVER_KIT_SSH_FROM) are never banned.\nignoreip = {$ignore}\n");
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
        printf '%s' {$jail} | asroot tee /etc/fail2ban/jail.d/server-kit.local >/dev/null
        asroot systemctl enable fail2ban >/dev/null 2>&1
        asroot systemctl restart fail2ban
        echo "step=fail2ban guarding SSH (never banning {$ignore})"
        SH;
    }

    /**
     * The hostname setup gives the server (the 'hostname' setting): its name in
     * server-kit by default, so the prompt says admin@production rather than a
     * cloud provider's droplet name. Null = leave it: turned off, not a valid
     * hostname, or a server reached by its .local name, which comes from the
     * hostname (mDNS) and would stop working.
     */
    public static function hostnameFor(Server $server): ?string
    {
        $setting = $server->setting('hostname', true);
        $name = match (true) {
            $setting === false || $setting === null => null,
            is_string($setting) && $setting !== '' => strtolower($setting),
            default => $server->name,
        };
        if ($name === null || str_ends_with(strtolower($server->host), '.local')) {
            return null;
        }

        return preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $name) ? $name : null;
    }

    /**
     * Set the hostname, and keep it: /etc/hosts resolves it (or sudo complains),
     * and cloud-init is told not to put the provider's name back at the next
     * boot. Takes effect in the prompt from the next login.
     */
    public static function hostname(Server $server): string
    {
        $name = self::hostnameFor($server);
        if ($name === null) {
            return '';
        }
        $want = escapeshellarg($name);

        return self::PRELUDE.<<<SH
        want={$want}
        old=\$(hostname)
        # /etc/hosts first, so sudo can resolve the new name as soon as it's set.
        if ! grep -qE "^127\.0\.1\.1[[:space:]]+\$want([[:space:]]|\$)" /etc/hosts; then
          if grep -q '^127\.0\.1\.1[[:space:]]' /etc/hosts; then asroot sed -i "s/^127\.0\.1\.1[[:space:]].*/127.0.1.1 \$want/" /etc/hosts
          else echo "127.0.1.1 \$want" | asroot tee -a /etc/hosts >/dev/null; fi
        fi
        if [ "\$old" != "\$want" ]; then
          asroot hostnamectl set-hostname "\$want" 2>/dev/null || { echo "\$want" | asroot tee /etc/hostname >/dev/null; asroot hostname "\$want"; }
        fi
        # cloud-init (DigitalOcean and most clouds) would put the droplet's name back at the next boot.
        if [ -d /etc/cloud/cloud.cfg.d ]; then
          printf 'preserve_hostname: true\nmanage_etc_hosts: false\n' | asroot tee /etc/cloud/cloud.cfg.d/99-server-kit-hostname.cfg >/dev/null
        fi
        if [ "\$old" != "\$want" ]; then echo "step=hostname \$want (was \$old): the prompt shows it from the next login"
        else echo "step=hostname \$want"; fi

        SH;
    }

    /** The web server (see webServer()), PHP-FPM with the configured extensions, Composer, optional Node, the app folder and the scheduler. */
    public static function laravel(Server $server, bool $switch = false): string
    {
        $packages = array_map(fn ($p) => escapeshellarg($p), self::phpPackages($server));
        $packageList = implode(' ', $packages);
        $node = $server->setting('standards.node') !== null
            ? "apt_get install --no-install-recommends nodejs npm >/dev/null\necho \"step=Node \$(node --version) and npm installed\""
            : '';

        $app = self::appUserScript($server);
        if ($server->path !== null) {
            $path = escapeshellarg($server->path);
            $app .= "\n".<<<SH
            app={$path}
            asroot install -d -m 2775 -o "\$a" -g www-data "\$app"
            if [ "\$(stat -c %U "\$app")" != "\$a" ]; then asroot chown -R "\$a":www-data "\$app"; fi
            echo "step=app folder \$app (owner \$a, group www-data)"
            SH;
            $app .= "\n".self::permissionsScript($server);
            if (! $server->setting('selftest', false)) {   // the selftest's app runs no jobs
                $app .= "\n".<<<SH
                line="* * * * * umask 007; cd {$path}/current 2>/dev/null || cd {$path}; [ -f artisan ] && php artisan schedule:run >> /dev/null 2>&1"
                # Only this app's line is replaced: other apps on this server keep theirs.
                { asroot crontab -u "\$a" -l 2>/dev/null | grep -vF "cd {$path}/current 2>/dev/null || cd {$path};" || true; echo "\$line"; } | asroot crontab -u "\$a" -
                # Not as the login user any more: it has sudo.
                if crontab -l 2>/dev/null | grep -q 'artisan schedule:run'; then
                  { crontab -l 2>/dev/null | grep -v 'artisan schedule:run' || true; } | crontab -
                  echo "step=scheduler removed from \$(id -un)'s crontab"
                fi
                echo "step=Laravel scheduler runs every minute as \$a"
                SH;
            }
            $app .= "\n".self::queueWorkersScript($server);
        }

        $database = Database::install($server);
        $aptInstall = self::aptInstall($server);
        [$upload, $post] = self::uploadLimits($server);
        $workers = self::fpmWorkers($server);

        return self::PRELUDE.<<<SH
        {$database}
        apt_get install --no-install-recommends php-fpm php-cli {$packageList} >/dev/null
        for unit in \$(asroot systemctl list-unit-files --no-legend 'php*-fpm.service' | awk '{print \$1}'); do asroot systemctl enable --now "\$unit" >/dev/null 2>&1; done
        if ! asroot systemctl list-units --no-legend --plain --state=active 'php*-fpm.service' | grep -q .; then echo "error=PHP-FPM did not start"; exit 1; fi
        echo "step=PHP \$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')-FPM installed (with: \$(echo {$packageList} | tr -d "'"))"
        {$aptInstall}

        # Files PHP creates (logs, cache, sessions, compiled views) are group-writable, so the
        # app user (scheduler, deploy) can write them too; setgid folders keep the group www-data.
        for unit in \$(asroot systemctl list-unit-files --no-legend 'php*-fpm.service' | awk '{print \$1}'); do
          f="/etc/systemd/system/\$unit.d/server-kit-umask.conf"
          if [ "\$(cat "\$f" 2>/dev/null)" != "\$(printf '[Service]\\nUMask=0007')" ]; then
            asroot install -d -m 755 "\$(dirname "\$f")"
            printf '[Service]\\nUMask=0007\\n' | asroot tee "\$f" >/dev/null
            asroot systemctl daemon-reload
            asroot systemctl restart "\$unit"
            echo "step=\${unit%.service} creates group-writable files (UMask 0007)"
          fi
        done

        # Upload limits: PHP's own (2M a file, 8M a request) are too small for most apps.
        ini=\$(printf 'upload_max_filesize = %s\\npost_max_size = %s' {$upload} {$post})
        for d in /etc/php/*/fpm/conf.d; do
          [ -d "\$d" ] || continue
          if [ "\$(cat "\$d/99-server-kit.ini" 2>/dev/null)" != "\$ini" ]; then
            printf '%s\\n' "\$ini" | asroot tee "\$d/99-server-kit.ini" >/dev/null
            v=\$(basename "\$(dirname "\$(dirname "\$d")")")
            asroot systemctl restart "php\$v-fpm" 2>/dev/null || true
            echo "step=PHP \$v accepts uploads up to "{$upload}" a file, "{$post}" a request"
          fi
        done

        {$workers}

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
        SH."\n".match (self::webServer($server)) {
            'caddy' => self::caddy($server, $switch),
            'nginx' => self::nginx($server, $switch),
            default => "echo 'step=no web server: neither caddy nor nginx is in the services of its type'\n",
        };
    }

    /**
     * The settings for sizing PHP-FPM's workers (standards.php.fpm), cleaned: null when server-kit should leave the pool alone.
     *
     * @return array{worker_mb: int, share: int, fixed: ?int, max_requests: int}|null
     */
    public static function fpmSettings(Server $server): ?array
    {
        $fpm = $server->setting('standards.php.fpm', []);
        if ($fpm === false || (is_array($fpm) && ($fpm['manage'] ?? true) === false)) {
            return null;
        }
        $fpm = (array) $fpm;
        $int = fn (string $key, int $default, int $min, int $max) => max($min, min($max, (int) ($fpm[$key] ?? $default)));
        $fixed = isset($fpm['max_children']) && (int) $fpm['max_children'] > 0 ? max(1, min(500, (int) $fpm['max_children'])) : null;

        return [
            'worker_mb' => $int('worker_mb', 40, 10, 1024),
            'share' => $int('memory_share', 25, 10, 90),
            'fixed' => $fixed,
            'max_requests' => $int('max_requests', 500, 0, 100000),
        ];
    }

    /**
     * Setup sizes each PHP version's pool from the server's RAM (Ubuntu's own 5 workers is the first limit a busy
     * site hits). Only the pm.* lines of www.conf are written, and only when they differ; the new file must pass
     * php-fpm's own test or the old one is put back. Run setup again after a resize. Hands off with standards.php.fpm = false.
     */
    public static function fpmWorkers(Server $server): string
    {
        $s = self::fpmSettings($server);
        if ($s === null) {
            return '# PHP-FPM workers: left as they are (standards.php.fpm is off)';
        }
        $fixed = $s['fixed'] ?? '';

        return strtr(<<<'SH'
        # PHP-FPM workers from the RAM: __SHARE__% of it for PHP, __MB__ MB a busy worker.
        mem_kb=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo)
        setpm() {   # file key value: change the line, un-comment it, or add it
          k=$(printf '%s' "$2" | sed 's/\./\\./g')
          if grep -qE "^[[:space:]]*$k[[:space:]]*=" "$1"; then asroot sed -i -E "s|^[[:space:]]*$k[[:space:]]*=.*|$2 = $3|" "$1"
          elif grep -qE "^;[[:space:]]*$k[[:space:]]*=" "$1"; then asroot sed -i -E "0,/^;[[:space:]]*$k[[:space:]]*=.*/s||$2 = $3|" "$1"
          else printf '%s = %s\n' "$2" "$3" | asroot tee -a "$1" >/dev/null; fi
        }
        for conf in /etc/php/*/fpm/pool.d/www.conf; do
          [ -f "$conf" ] || continue
          v=$(basename "$(dirname "$(dirname "$(dirname "$conf")")")")
          max=__FIXED__
          [ -n "$max" ] || { max=$(( mem_kb * __SHARE__ / 100 / (__MB__ * 1024) )); [ "$max" -ge 5 ] || max=5; [ "$max" -le 200 ] || max=200; }
          start=$(( (max + 3) / 4 )); [ "$start" -ge 1 ] || start=1
          minspare=$(( max / 8 )); [ "$minspare" -ge 1 ] || minspare=1; [ "$minspare" -le "$start" ] || minspare=$start
          maxspare=$(( (max + 2) / 3 )); [ "$maxspare" -ge "$start" ] || maxspare=$start; [ "$maxspare" -le "$max" ] || maxspare=$max
          [ "$start" -le "$max" ] || start=$max
          before=$(asroot cksum < "$conf")
          backup=$(mktemp); asroot cp "$conf" "$backup"
          setpm "$conf" pm dynamic
          setpm "$conf" pm.max_children "$max"
          setpm "$conf" pm.start_servers "$start"
          setpm "$conf" pm.min_spare_servers "$minspare"
          setpm "$conf" pm.max_spare_servers "$maxspare"
          setpm "$conf" pm.max_requests __REQUESTS__
          if [ "$before" != "$(asroot cksum < "$conf")" ]; then
            if ! out=$(asroot "php-fpm$v" -t 2>&1); then
              asroot cp "$backup" "$conf"; rm -f "$backup"
              echo "error=PHP $v's new worker settings don't pass php-fpm's own test, so the old ones were kept: $(printf '%s' "$out" | grep -E 'ERROR|error' | head -1 | cut -c1-200)"; exit 1
            fi
            asroot systemctl reload "php$v-fpm" 2>/dev/null || asroot systemctl restart "php$v-fpm" 2>/dev/null || true
            echo "step=PHP $v runs up to $max workers (this server has $((mem_kb / 1024)) MB: __SHARE__% of it for PHP, __MB__ MB a worker), $start ready, $maxspare at most idle"
          else
            echo "step=PHP $v already runs up to $max workers"
          fi
          rm -f "$backup"
        done
        SH, ['__SHARE__' => (string) $s['share'], '__MB__' => (string) $s['worker_mb'], '__FIXED__' => (string) $fixed, '__REQUESTS__' => (string) $s['max_requests']]);
    }

    /**
     * PHP's upload limits (standards.php.upload_max_filesize and post_max_size),
     * shell-quoted. Only digits and K, M or G are let through.
     *
     * @return array{0: string, 1: string}
     */
    public static function uploadLimits(Server $server): array
    {
        $size = function (string $key, string $default) use ($server): string {
            $value = strtoupper(trim((string) $server->setting("standards.php.{$key}", $default)));

            return escapeshellarg(preg_match('/^\d+[KMG]?$/', $value) ? $value : $default);
        };

        return [$size('upload_max_filesize', '64M'), $size('post_max_size', '80M')];
    }

    /**
     * What laravel() or python() will do on this server, one item per line, for
     * setup to show before it asks. Built from the same settings the scripts use.
     *
     * @return list<string>
     */
    public static function summary(Server $server): array
    {
        // standards.services that setup doesn't install: health checks them, you install them.
        $own = array_diff(\PaulBonnette\ServerKit\Health\Checks\Services::units($server), ['caddy', 'nginx', 'php*-fpm', 'cron', 'ssh', 'sshd', ...array_keys(Database::SERVICES)]);
        $yours = $own !== [] ? 'not installed by setup, only checked by health: '.implode(', ', $own) : null;

        if ($server->app === 'vault') {
            return Vault::summary($server);
        }
        if ($server->app !== 'laravel') {
            return array_values(array_filter([
                'python3 with venv and pip, git',
                'app folder '.PythonDeploy::path($server).', owned by the user '.PythonDeploy::user($server).' (runs the project: no password, no sudo)',
                ...self::piSummary($server),
                $yours,
            ]));
        }

        $host = self::siteHost($server);
        $web = match (self::webServer($server)) {
            'caddy' => $host !== '' && $server->path !== null
                ? 'Caddy serving '.self::siteUrl($server).' once its DNS points here'.(self::alias($host) !== null && self::sitePort($server) === 443 && ! self::isPlain($server) ? ' (and '.self::alias($host).' too, if it does)' : '')
                    .(self::isPlain($server) ? ': plain http, no certificate' : (self::dnsChallenge($server) !== null ? ": certificate through ".self::DNS_PROVIDERS[self::dnsChallenge($server)]['name']."'s DNS, renews itself" : ': certificate over port 443, renews itself').($server->setting('app.http_redirect', false) && ! self::isPlain($server) ? '; port '.(int) $server->setting('app.redirect_port', 80).' only redirects to https' : ''))
                : "Caddy, serving nothing until there's a domain (SERVER_KIT_n_URL) and app folder",
            'nginx' => $host !== '' && $server->path !== null
                ? 'nginx serving '.self::siteUrl($server).', HTTPS only (port 443): certificate through '.(self::dnsChallenge($server) !== null ? self::DNS_PROVIDERS[self::dnsChallenge($server)]['name']."'s DNS" : 'a DNS provider (set SERVER_KIT_n_DNS)').', renewed by certbot'
                : "nginx, serving nothing until there's a domain (SERVER_KIT_n_URL) and app folder",
            default => 'no web server (neither caddy nor nginx is in the services of its type)',
        };
        $extensions = array_map(fn ($p) => preg_replace('/^php-/', '', $p), self::phpPackages($server));
        $node = $server->setting('standards.node');

        return array_values(array_filter([
            $web,
            Database::summary($server),
            'PHP-FPM'.($extensions !== [] ? ' with '.implode(', ', $extensions) : '').(self::fpmSettings($server) !== null ? ', its workers sized from the server\'s RAM' : ''),
            'Composer'.($node !== null ? ', Node and npm' : ''),
            'app user '.self::appUser($server).': runs the app, no sudo (taken away if it has any)',
            $server->path !== null
                ? "app folder {$server->path}, owned by ".self::appUser($server).(! $server->setting('selftest', false) ? ', with the Laravel scheduler in its crontab' : '')
                : 'no app folder yet',
            self::queueWorkers($server) > 0 && $server->path !== null
                ? self::queueWorkers($server).' queue worker'.(self::queueWorkers($server) === 1 ? '' : 's').' as '.self::appUser($server).': php artisan '.self::queueCommand($server).' (systemd server-kit-queue@N, restarted at each deploy)'
                : null,
            self::hasStats($server) ? 'access log for composer server stats (GoAccess), kept '.self::accessLogDays($server).' days, and daily visitor numbers kept for trends (no addresses)' : null,
            $yours,
        ]));
    }

    /**
     * The app user (app.user): owns the app and runs Composer, Artisan and the
     * scheduler. It gets no sudo, so code from the app or a dependency can't
     * become root; sudo it had from server-kit (or the sudo group) is taken away.
     * Sets $a for the rest of the script.
     */
    private static function appUserScript(Server $server): string
    {
        $user = escapeshellarg(self::appUser($server));

        return <<<SH
        a={$user}
        if [ "\$(id -un)" = "\$a" ]; then echo "error=logged in as \$a, the app user, which must not have sudo. Run: composer server user (it makes a separate admin user), then set up again"; exit 1; fi
        if ! id "\$a" >/dev/null 2>&1; then
          asroot useradd --create-home --shell /bin/bash "\$a"
          echo "step=created app user \$a (no password, no sudo, no SSH keys)"
        fi
        asroot usermod -aG www-data "\$a"
        if [ -e "/etc/sudoers.d/90-server-kit-\$a" ]; then asroot rm -f "/etc/sudoers.d/90-server-kit-\$a"; echo "step=sudo taken away from \$a (server-kit's sudoers rule)"; fi
        if id -nG "\$a" | tr ' ' '\n' | grep -qxE 'sudo|admin|wheel'; then
          for g in sudo admin wheel; do asroot gpasswd -d "\$a" "\$g" >/dev/null 2>&1 || true; done
          echo "step=\$a removed from the sudo group"
        fi
        SH;
    }

    /** The user that owns and runs the app (app.user, default 'deploy'). */
    public static function appUser(Server $server): string
    {
        return UserSetup::validateName((string) $server->setting('app.user', 'deploy'));
    }

    /**
     * Which web server a laravel server gets: whichever of 'caddy' and 'nginx' is in
     * standards.services (caddy if both), or null for none. Only Caddy comes with
     * HTTPS certificates; nginx is installed with its default site, nothing more.
     */
    public static function webServer(Server $server): ?string
    {
        $services = (array) $server->setting('standards.services', []);
        foreach (['caddy', 'nginx'] as $web) {
            if (in_array($web, $services, true)) {
                return $web;
            }
        }

        return null;
    }

    /** The other web server: what a server of this one's type must not be running. */
    private static function otherWeb(string $web): string
    {
        return $web === 'caddy' ? 'nginx' : 'caddy';
    }

    /** Read-only: is each web server installed here, and is it running? caddy=active|installed|no, nginx=... */
    public static function webServers(): string
    {
        return self::PRELUDE.<<<'SH'
        for w in caddy nginx; do
          if dpkg-query -W -f='${Status}' "$w" 2>/dev/null | grep -q 'install ok installed'; then
            if systemctl is-active -q "$w" 2>/dev/null; then echo "$w=active"; else echo "$w=installed"; fi
          else echo "$w=no"; fi
        done
        SH."\n";
    }

    /**
     * The start of a web server's script. The other web server is still there?
     *  - setup said yes to switching ($switch): packages are installed without starting (policy-rc.d), so
     *    the old one keeps serving until the new one's config has passed its own test; self::handover() then swaps them.
     *  - no: if the other one is running, stop here and say how to switch. A removed one leaves nothing in the way.
     */
    private static function switchGuard(Server $server, string $web, bool $switch): string
    {
        $other = self::otherWeb($web);
        $name = ['caddy' => 'Caddy', 'nginx' => 'nginx'];
        $keepType = $web === 'nginx' ? 'laravel-caddy' : 'laravel-nginx';
        $start = <<<SH
        other_installed=no
        if dpkg-query -W -f='\${Status}' {$other} 2>/dev/null | grep -q 'install ok installed'; then other_installed=yes; fi
        SH;
        if (! $switch) {
            return $start."\nif [ \"\$other_installed\" = yes ] && systemctl is-active -q {$other}; then echo \"error=this server runs {$name[$other]}, but its type ({$server->type}) is a {$name[$web]} server. To switch it: composer server setup {$server->name} (it asks first, and keeps {$name[$other]}'s settings). To keep {$name[$other]} instead: composer server edit {$server->name} --type={$keepType}\"; exit 1; fi\n";
        }

        return $start."\nif [ \"\$other_installed\" = yes ]; then\n"
            ."  # Nothing is started while packages are installed: the old web server keeps its ports until the new one is ready.\n"
            ."  printf '#!/bin/sh\\nexit 101\\n' | asroot tee /usr/sbin/policy-rc.d >/dev/null; asroot chmod 755 /usr/sbin/policy-rc.d\n"
            ."  trap 'asroot rm -f /usr/sbin/policy-rc.d' EXIT\n"
            ."fi\n";
    }

    /** Just before the new web server starts: the old one stops, is removed and its settings stay. */
    private static function handover(Server $server, string $web, bool $switch): string
    {
        if (! $switch) {
            return '';
        }
        $other = self::otherWeb($web);
        $label = $other === 'caddy' ? 'Caddy' : 'nginx';
        $folder = $other === 'caddy' ? '/etc/caddy' : '/etc/nginx';
        $undo = $other === 'caddy' ? <<<'SH'
          # Setup replaced Debian's Caddy with one that has the DNS plugin: put the original back first.
          if [ -e /usr/bin/caddy.default ]; then
            asroot update-alternatives --remove-all caddy >/dev/null 2>&1 || true
            asroot rm -f /usr/bin/caddy.custom
            asroot dpkg-divert --remove --rename /usr/bin/caddy >/dev/null 2>&1 || true
          fi
        SH : <<<'SH'
          asroot systemctl disable --now certbot.timer >/dev/null 2>&1 || true
        SH;
        $note = $other === 'caddy' ? ' and its certificates in /var/lib/caddy' : '';

        return <<<SH
        if [ "\$other_installed" = yes ]; then
          asroot systemctl disable --now {$other} >/dev/null 2>&1 || true
        {$undo}
          apt_get remove {$other} >/dev/null
          asroot rm -f /usr/sbin/policy-rc.d
          echo "step={$label} stopped and removed. Its settings stay in {$folder}{$note}: to bring it back, set the type of {$server->name} to its old one and run setup. To delete them for good: sudo apt-get purge {$other}"
        fi

        SH."\n";
    }

    /**
     * nginx serves the app over HTTPS only (port 443). Its certificate comes from Let's Encrypt through
     * the DNS provider (certbot with the provider's plugin), so no port but 443 is ever open, and certbot's
     * timer renews it and reloads nginx. Each app is one file, /etc/nginx/conf.d/server-kit-NAME.conf.
     * The config is tested (nginx -t) before it is used: a bad one is put back as it was. Safe to run again.
     */
    public static function nginx(Server $server, bool $switch = false): string
    {
        $host = self::siteHost($server);
        $path = (string) $server->path;
        $challenge = self::dnsChallenge($server);
        $guard = self::switchGuard($server, 'nginx', $switch);
        $handover = self::handover($server, 'nginx', $switch);
        $hook = <<<'SH'
        hook=/etc/letsencrypt/renewal-hooks/deploy/server-kit-nginx
        want=$(printf '#!/bin/sh\n# Written by server-kit: nginx takes up a renewed certificate.\nsystemctl is-active -q nginx && systemctl reload nginx || true')
        if [ "$(cat $hook 2>/dev/null)" != "$want" ]; then
          asroot install -d /etc/letsencrypt/renewal-hooks/deploy
          printf '%s\n' "$want" | asroot tee $hook >/dev/null; asroot chmod 755 $hook
        fi
        SH;
        $common = <<<SH
        {$guard}
        apt_get install --no-install-recommends nginx >/dev/null
        restart=no
        reload=no

        # systemd starts nginx again if it stops.
        dropin=/etc/systemd/system/nginx.service.d/server-kit.conf
        want=\$(printf '[Service]\\nRestart=on-failure\\nRestartSec=5s')
        if [ "\$(cat \$dropin 2>/dev/null)" != "\$want" ]; then
          asroot install -d /etc/systemd/system/nginx.service.d
          printf '%s\\n' "\$want" | asroot tee \$dropin >/dev/null
          asroot systemctl daemon-reload
          restart=yes
        fi
        echo "step=nginx installed, restarted by systemd if it stops"

        # Ubuntu's own "welcome" site (port 80, which is closed) goes. Its file stays in sites-available.
        if [ -L /etc/nginx/sites-enabled/default ]; then asroot rm -f /etc/nginx/sites-enabled/default; reload=yes; echo "step=nginx's default welcome site switched off (it stays in /etc/nginx/sites-available)"; fi
        SH;

        if ($host === '' || $path === '') {
            $missing = implode(' and ', array_filter([$host === '' ? 'no domain' : null, $path === '' ? 'no app folder' : null]));
            $fix = $host === '' ? " (composer server edit {$server->name} --url=example.com)" : '';

            $idleText = escapeshellarg("step=nginx running, serving nothing yet: {$missing}{$fix}");

            return self::PRELUDE.$common."\n".$handover.<<<SH
            asroot systemctl enable nginx >/dev/null 2>&1
            if [ "\$restart" = yes ] || ! systemctl is-active -q nginx; then asroot systemctl restart nginx; elif [ "\$reload" = yes ]; then asroot systemctl reload nginx; fi
            echo {$idleText}

            SH;
        }
        if (! preg_match('/^[a-z0-9.-]+$/', $host) || ! preg_match('#^/[A-Za-z0-9._/-]*$#', $path)) {
            return self::PRELUDE."echo 'error=the domain or app folder has characters nginx config can'\\''t take: use letters, digits, dots, dashes (and / in the folder)'; exit 1\n";
        }
        if ($challenge === null) {
            return self::PRELUDE."echo ".escapeshellarg("error={$server->name} is an nginx server, and nginx gets certificates only through a DNS provider: composer server edit {$server->name} --dns=cloudflare --dns-token=THE_TOKEN")."; exit 1\n";
        }

        $provider = self::DNS_PROVIDERS[$challenge];
        [$dns, $found] = Dns::check($host, $server);
        $dnsStep = 'step='.($found === []
            ? "{$host} has no DNS record yet: add an A record for it ({$server->host}, or the address people reach it at). The certificate doesn't need one"
            : "{$host} → ".implode(', ', $found)." (its certificate comes through {$provider['name']}'s DNS: where it points doesn't matter to that)");

        // The www. name joins the site and its certificate only when its DNS already points where the domain's does.
        $names = [$host];
        $wwwStep = '';
        $alias = self::alias($host);
        if ($alias !== null) {
            $addresses = Dns::resolve($host) ?? [];
            if ($addresses !== [] && array_intersect($addresses, Dns::resolve($alias) ?? []) !== []) {
                $names[] = $alias;
                $wwwStep = "step={$alias} redirects to {$host}";
            } else {
                $wwwStep = "step={$alias} left out: its DNS doesn't point to the same address as {$host} yet. Add a CNAME {$alias} → {$host}, then deploy again";
            }
        }
        [$upload, $post] = self::uploadLimits($server);
        $domains = implode(' ', array_map(fn ($n) => '-d '.escapeshellarg($n), $names));
        $cert = escapeshellarg("/etc/letsencrypt/live/{$host}");
        $credentials = self::certbotCredentials($challenge);
        $package = escapeshellarg($provider['certbot_package']);
        $token = escapeshellarg("{$provider['certbot_key']} = ".$server->setting('app.dns_token')."\n");
        $conflict = self::siteConflictScript($server);
        $hostArg = escapeshellarg($host);
        $siteName = escapeshellarg("/etc/nginx/conf.d/server-kit-{$server->name}.conf");
        $security = [
            'Strict-Transport-Security' => 'max-age=31536000',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'; base-uri 'self'; object-src 'none'",
        ];
        $headers = '';
        foreach ($security as $header => $value) {
            $headers .= "    add_header {$header} \"{$value}\" always;\n";
        }
        $serverNames = implode(' ', $names);
        $redirect = '';
        $authMap = \PaulBonnette\ServerKit\Setup\BasicAuth::nginxMap($server);
        $authLines = \PaulBonnette\ServerKit\Setup\BasicAuth::nginxLines($server);
        $site = <<<NGINX
        # Written by server-kit for {$server->name} (setup and deploy): changes here are replaced.
        {$authMap}server {
            listen 443 ssl;
            listen [::]:443 ssl;
            __H2__
            server_name {$host};
            root __ROOT__;
            index index.php;
            server_tokens off;
            {$authLines}
            ssl_certificate /etc/letsencrypt/live/{$host}/fullchain.pem;
            ssl_certificate_key /etc/letsencrypt/live/{$host}/privkey.pem;
            ssl_protocols TLSv1.2 TLSv1.3;
            ssl_session_cache shared:SSL:10m;
            ssl_session_timeout 1d;
            ssl_session_tickets off;

        {$headers}
            client_max_body_size {$post};
            gzip on;
            gzip_types text/plain text/css application/json application/javascript text/xml application/xml image/svg+xml;

            # Dotfiles (.env, .git) are never served; Let's Encrypt's own folder is not used here.
            location ~ /\.(?!well-known) { deny all; }

            location / { try_files \$uri \$uri/ /index.php?\$query_string; }

            # Only Laravel's front controller runs: a .php anywhere else (an upload in storage) never does.
            location = /index.php {
                include fastcgi_params;
                fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
                fastcgi_param DOCUMENT_ROOT \$realpath_root;
                fastcgi_pass unix:__SOCK__;
            }
            location ~ \.php\$ { return 404; }
        }

        NGINX;
        if (count($names) > 1) {
            $site .= <<<NGINX

            server {
                listen 443 ssl;
                listen [::]:443 ssl;
                __H2__
                server_name {$alias};
                ssl_certificate /etc/letsencrypt/live/{$host}/fullchain.pem;
                ssl_certificate_key /etc/letsencrypt/live/{$host}/privkey.pem;
                ssl_protocols TLSv1.2 TLSv1.3;
                add_header Strict-Transport-Security "max-age=31536000" always;
                return 301 https://{$host}\$request_uri;
            }

            NGINX;
        }
        $siteFile = escapeshellarg($site);
        $appPath = escapeshellarg($path);
        $htpasswd = escapeshellarg(\PaulBonnette\ServerKit\Setup\BasicAuth::htpasswd($server));
        $htpasswdContent = \PaulBonnette\ServerKit\Setup\BasicAuth::htpasswdContent($server);
        // The password file: only the hash is on the server. Readable by nginx's workers (www-data), not by everyone.
        $pwQuoted = escapeshellarg((string) $htpasswdContent);
        $htpasswdStep = $htpasswdContent === null ? '' : <<<SH
        newpw=\$(mktemp); printf '%s' {$pwQuoted} > "\$newpw"
        if ! asroot cmp -s "\$newpw" {$htpasswd} 2>/dev/null || [ "\$(asroot stat -c '%a %U:%G' {$htpasswd} 2>/dev/null)" != "640 root:www-data" ]; then
          asroot install -m 640 -o root -g www-data "\$newpw" {$htpasswd}; reload=yes
          echo "step=the site asks for a user name and password (nginx, hash only on the server)"
        fi
        rm -f "\$newpw"
        SH;
        $htpasswdGone = $htpasswdContent !== null ? '' : <<<SH
        if [ -f {$htpasswd} ]; then asroot rm -f {$htpasswd}; reload=yes; echo "step=the site no longer asks for a password"; fi
        SH;
        $dnsStep = 'echo '.escapeshellarg($dnsStep);
        $wwwStep = $wwwStep !== '' ? 'echo '.escapeshellarg($wwwStep) : '';
        $domainsShown = escapeshellarg($serverNames);
        $summary = "step=nginx serves https://{$host} from \$root (certificate from Let's Encrypt through {$provider['name']}'s DNS, no inbound port but 443, renewed by certbot)";

        return self::PRELUDE.$common.<<<SH

        # Certificates: certbot with the DNS provider's plugin, and its timer.
        apt_get install --no-install-recommends certbot {$package} >/dev/null
        cred={$credentials}
        newcred=\$(mktemp)
        printf '%s' {$token} > "\$newcred"
        if ! asroot cmp -s "\$newcred" "\$cred" 2>/dev/null || [ "\$(asroot stat -c '%a %U:%G' "\$cred" 2>/dev/null)" != "600 root:root" ]; then
          asroot install -m 600 -o root -g root "\$newcred" "\$cred"
          echo "step=the {$provider['name']} token is in \$cred (only root can read it)"
        fi
        rm -f "\$newcred"
        {$hook}
        asroot systemctl enable --now certbot.timer >/dev/null 2>&1 || echo "step=! certbot's renewal timer couldn't be started: composer server run --server={$server->name} -- sudo systemctl status certbot.timer"
        if ! out=\$(asroot certbot certonly --non-interactive --agree-tos --register-unsafely-without-email --{$provider['certbot_option']} --{$provider['certbot_option']}-credentials "\$cred" --{$provider['certbot_option']}-propagation-seconds 30 --cert-name {$hostArg} --keep-until-expiring --expand {$domains} 2>&1); then
          echo "error=couldn't get a certificate for {$serverNames} through {$provider['name']}'s DNS: \$(printf '%s' "\$out" | grep -vE '^[[:space:]]*\$' | tail -3 | tr '\\n' ' ' | cut -c1-400). Check the token (it must be allowed to edit the domain's zone), then run this again"
          exit 1
        fi
        case "\$out" in *"not yet due for renewal"*) echo "step=certificate for {$serverNames} is in place" ;; *"Successfully received"*|*"Congratulations"*) echo "step=certificate for {$serverNames} received from Let's Encrypt" ;; esac

        app={$appPath}
        root="\$app/public"
        if [ -L "\$app/current" ]; then root="\$app/current/public"; fi
        sock=\$(ls /run/php/php*-fpm.sock 2>/dev/null | grep -v '/php-fpm.sock\$' | sort -V | tail -1)
        if [ -z "\$sock" ]; then echo "error=no PHP-FPM socket in /run/php"; exit 1; fi
        {$conflict}

        {$htpasswdStep}
        # This app's site file; the config is tested before it is used.
        site={$siteName}
        version=\$(nginx -v 2>&1 | sed 's/.*nginx\\///; s/[^0-9.].*//')
        if dpkg --compare-versions "\$version" ge 1.25.1; then h2='http2 on;'; else h2='# (this nginx puts http2 on the listen line)'; fi
        newsite=\$(mktemp); oldsite=\$(mktemp)
        printf '%s' {$siteFile} | sed -e "s|__ROOT__|\$root|" -e "s|__SOCK__|\$sock|" -e "s|__H2__|\$h2|" > "\$newsite"
        if [ "\$h2" != 'http2 on;' ]; then sed -i 's|listen 443 ssl;|listen 443 ssl http2;|; s|listen \\[::\\]:443 ssl;|listen [::]:443 ssl http2;|' "\$newsite"; fi
        chmod 644 "\$newsite"
        had=no; if [ -f "\$site" ]; then asroot cp "\$site" "\$oldsite"; had=yes; fi
        if ! asroot cmp -s "\$newsite" "\$site" 2>/dev/null; then
          asroot install -m 644 "\$newsite" "\$site"
          if ! out=\$(asroot nginx -t 2>&1); then
            if [ "\$had" = yes ]; then asroot install -m 644 "\$oldsite" "\$site"; else asroot rm -f "\$site"; fi
            rm -f "\$newsite" "\$oldsite"
            echo "error=the new nginx config is not valid, the old one was kept: \$(printf '%s' "\$out" | grep -E 'emerg|error' | head -1 | cut -c1-300)"
            exit 1
          fi
          reload=yes
        elif ! out=\$(asroot nginx -t 2>&1); then
          rm -f "\$newsite" "\$oldsite"
          echo "error=nginx's config is not valid: \$(printf '%s' "\$out" | grep -E 'emerg|error' | head -1 | cut -c1-300)"
          exit 1
        fi
        rm -f "\$newsite" "\$oldsite"
        {$htpasswdGone}
        {$handover}
        asroot systemctl enable nginx >/dev/null 2>&1
        if [ "\$restart" = yes ] || ! systemctl is-active -q nginx; then asroot systemctl restart nginx
        elif [ "\$reload" = yes ]; then asroot systemctl reload nginx
        fi
        sleep 1
        if ! systemctl is-active -q nginx; then echo "error=nginx did not start: \$(asroot journalctl -u nginx -n 1 --no-pager -o cat 2>/dev/null)"; exit 1; fi
        echo "{$summary}"
        {$dnsStep}
        {$wwwStep}

        SH;
    }

    /**
     * Caddy serves the app over HTTPS and gets and renews its certificate by itself.
     * Each app is its own file in /etc/caddy/sites (the Caddyfile imports them all), so several
     * apps, on one domain with different ports or on different domains, don't replace each other:
     * the port is the :PORT at the end of SERVER_KIT_n_URL (443 if left out, 80 is plain http).
     * Let's Encrypt checks the domain over port 443 (TLS-ALPN-01). Port 80 only
     * redirects to https (app.http_redirect), with HSTS on the https site so a
     * browser goes straight there afterwards. systemd restarts Caddy if
     * it stops. Safe to run again: a new Caddyfile is reloaded gracefully, nothing else is touched.
     *
     * The domain is served only when its DNS points at the server (looked up from
     * this computer): one pointing elsewhere, with no record, or behind Cloudflare's
     * proxy can never pass Let's Encrypt's check, and each failed try counts toward
     * its limit of 5 an hour. A bare domain (example.com) also gets www.example.com,
     * redirecting to it; a www. domain gets the bare one. Only when DNS already
     * points that name at the same address, for the same reason.
     */
    public static function caddy(Server $server, bool $switch = false): string
    {
        $host = self::siteHost($server);
        $path = (string) $server->path;
        $port = self::sitePort($server);
        $address = $port === 443 ? '' : ":{$port}";   // appended to the domain
        $plain = self::isPlain($server);

        $challenge = self::dnsChallenge($server);
        $site = '';
        $wwwStep = '';
        $dnsStep = '';
        $missing = implode(' and ', array_filter([
            $host === '' ? 'no domain' : null,
            $path === '' ? 'no app folder' : null,
        ]));
        $fix = $host === '' ? " (composer server edit {$server->name} --url=example.com)" : '';
        $idle = "step=Caddy running, serving nothing yet: {$missing}{$fix}";
        if ($host !== '' && $path !== '') {
            if (! preg_match('/^[a-z0-9.-]+$/', $host) || ! preg_match('#^/[A-Za-z0-9._/-]*$#', $path)) {
                return self::PRELUDE."echo 'error=the domain or app folder has characters Caddy config can'\''t take: use letters, digits, dots, dashes (and / in the folder)'; exit 1\n";
            }
            [$dns, $found] = Dns::check($host, $server);
            $dnsStep = 'step='.Dns::describe($dns, $host, $found, $server);
            if ($challenge !== null) {
                // The certificate is made through the DNS provider, so where the domain points doesn't matter to it (a LAN address is fine).
                $dnsStep = 'step='.($found === []
                    ? "{$host} has no DNS record yet: add an A record for it ({$server->host}, or the address people reach it at). The certificate doesn't need one"
                    : "{$host} → ".implode(', ', $found).' (its certificate comes through '.self::DNS_PROVIDERS[$challenge]['name']."'s DNS: where it points doesn't matter to that)");
            } elseif (in_array($dns, [Dns::ELSEWHERE, Dns::NONE, Dns::PROXIED], true) && $server->setting('app.dns_check', true)) {
                $dnsStep = 'step=! '.Dns::describe($dns, $host, $found, $server);
                $idle = "step=! {$host} is left out of Caddy until it points here, so no certificate attempts fail. Deploy again once it does";
                $host = '';
            }
        }
        $keep = self::accessLogDays($server);
        $log = $keep === null ? '' : <<<CADDY

            \tlog {
            \t\toutput file /var/log/caddy/access.log {
            \t\t\troll_disabled
            \t\t}
            \t\tformat json
            \t}
            CADDY;
        $scheme = $plain ? 'http://' : '';
        $portPart = ($plain ? $port === 80 : $port === 443) ? '' : $address;
        $manual = ! $plain && (string) $server->setting('app.dns', '') === 'manual' && $host !== '';
        $tlsDirective = $manual ? "tls ".self::MANUAL_CERTS."/{$host}.crt ".self::MANUAL_CERTS."/{$host}.key" : 'import '.($challenge !== null ? "tls-{$challenge}" : 'tls-443');
        $tlsLine = $plain ? '' : "\n\t{$tlsDirective}";
        // Only for a site on the default port: http://domain then has one obvious place to go.
        $redirect = ! $plain && $server->setting('app.http_redirect', false);
        $from = (int) $server->setting('app.redirect_port', 80);   // the unencrypted port that forwards here
        $hsts = $redirect ? "\n\theader ?Strict-Transport-Security \"max-age=31536000\"" : '';
        // How much of a page's address other sites are told when a link is followed; the app's own header wins.
        $referrer = "\n\theader ?Referrer-Policy \"strict-origin-when-cross-origin\"";
        // A baseline no ordinary page trips over: no framing by other sites, no plugins, no <base> pointing away.
        // Scripts and styles are left alone: only the app knows what it loads, and its own header wins.
        $csp = "\n\theader ?Content-Security-Policy \"frame-ancestors 'self'; base-uri 'self'; object-src 'none'\"";
        // Files are what their type says (no guessing a script out of an upload); X-Frame-Options is frame-ancestors for older browsers.
        $sniff = "\n\theader ?X-Content-Type-Options \"nosniff\"\n\theader ?X-Frame-Options \"SAMEORIGIN\"";
        $auth = \PaulBonnette\ServerKit\Setup\BasicAuth::caddy($server);
        if ($host !== '' && $path !== '') {
            $site = <<<CADDY

            {$scheme}{$host}{$portPart} {
            \troot * __ROOT__
            \tencode zstd gzip
            {$auth}            \t# Only Laravel's front controller runs: a .php anywhere else (an upload in storage) never does.
            \t@otherPhp {
            \t\tpath *.php
            \t\tnot path /index.php
            \t}
            \trespond @otherPhp 404
            \tphp_fastcgi unix/__SOCK__
            \tfile_server{$referrer}{$sniff}{$csp}{$hsts}{$tlsLine}{$log}
            }

            CADDY;
            if ($redirect) {
                $site .= self::redirectFromHttp($host, $host, $from, $port);
            }

            $alias = $port === 443 && ! $plain ? self::alias($host) : null;   // the www. name only where the domain has its default port
            if ($alias !== null) {
                $addresses = Dns::resolve($host) ?? [];
                if ($addresses !== [] && array_intersect($addresses, Dns::resolve($alias) ?? []) !== []) {
                    $site .= <<<CADDY

                    {$alias} {
                    \tredir https://{$host}{uri} permanent{$hsts}
                    \t{$tlsDirective}
                    }

                    CADDY;
                    if ($redirect) {
                        $site .= self::redirectFromHttp($alias, $host, $from, 443);
                    }
                    $wwwStep = "step={$alias} redirects to {$host}";
                } else {
                    $wwwStep = "step={$alias} left out: its DNS doesn't point to the same address as {$host} yet. Add a CNAME {$alias} → {$host}, then deploy again";
                }
            }
        }

        // The same for every app on the server, so each way to get a certificate is here, and a site file picks its own.
        $dnsSnippets = '';
        foreach (self::DNS_PROVIDERS as $key => $provider) {
            $dnsSnippets .= "\n(tls-{$key}) {\n\ttls {\n\t\tdns {$key} {env.{$provider['variable']}}\n\t\tresolvers 1.1.1.1 1.0.0.1\n\t}\n}\n";
        }
        $caddyfile = escapeshellarg(<<<CADDY
        # Written by server-kit (setup and deploy): changes here are replaced.
        # One file a site in /etc/caddy/sites, one for each app server-kit sets up on this server.
        # Certificates come from Let's Encrypt over port 443 (TLS-ALPN), or through a DNS provider (SERVER_KIT_n_DNS):
        # each site file says which. Port 80 is only in a site file that says so.
        {
        \tauto_https disable_redirects
        }

        (tls-443) {
        \ttls {
        \t\tissuer acme {
        \t\t\tdisable_http_challenge
        \t\t}
        \t}
        }
        {$dnsSnippets}

        import /etc/caddy/sites/*.caddy

        CADDY);
        $siteFile = escapeshellarg("# Written by server-kit for {$server->name} (setup and deploy): changes here are replaced.\n".($site === '' ? "# Nothing to serve yet.\n" : $site));
        $siteName = escapeshellarg("/etc/caddy/sites/{$server->name}.caddy");
        $app = escapeshellarg($path);
        $hostArg = escapeshellarg($site !== '' ? $host : '');   // empty: no site to serve
        $certHost = escapeshellarg($site !== '' && ! $plain ? $host : '');   // plain http has no certificate to wait for
        $wwwStep = $wwwStep !== '' ? 'echo '.escapeshellarg($wwwStep) : '';
        $dnsStep = $dnsStep !== '' ? 'echo '.escapeshellarg($dnsStep) : '';
        $idle = escapeshellarg($idle);
        $conflict = $site !== '' ? self::siteConflictScript($server) : '';
        $shownScheme = $plain ? 'http' : 'https';
        $shownPort = $port === 443 && ! $plain ? '' : ":{$port}";
        $shownCert = match (true) {
            $plain => 'plain http, no certificate',
            $manual => "certificate from Let's Encrypt, added by hand (composer server certificate {$server->name}) every ~60 days",
            $challenge !== null => "certificate from Let's Encrypt through ".self::DNS_PROVIDERS[$challenge]['name']."'s DNS, no inbound port needed, renews itself",
            default => "certificate from Let's Encrypt over port 443, renews itself",
        };
        $manualGuard = $manual ? sprintf(<<<'SH'
        if [ ! -f %1$s/%2$s.crt ]; then
          printf '# Written by server-kit for %3$s: waiting for its certificate (composer server certificate %3$s).\n' > "$newsite"
          echo "step=! %2$s waits for its certificate, and is not served until it has one: composer server certificate %3$s"
        fi
        SH, self::MANUAL_CERTS, $host, $server->name) : '';
        $plugin = $challenge !== null ? str_replace('$SERVER', $server->name, self::caddyPlugin($challenge))."\n".self::dnsToken($server, $challenge) : '';
        // No app on this server uses the token any more: it goes.
        $tokenCleanup = $challenge !== null ? '' : <<<'SH'
        if [ -f /etc/caddy/dns.env ] && ! asroot grep -qs 'import tls-cloudflare' /etc/caddy/sites/*.caddy; then
          asroot rm -f /etc/caddy/dns.env; restart=yes
          echo "step=no app here uses a DNS token any more: /etc/caddy/dns.env removed"
        fi
        SH;
        $logSetup = $keep === null ? '' : self::accessLogSetup($keep);

        $guard = self::switchGuard($server, 'caddy', $switch);
        $handover = self::handover($server, 'caddy', $switch);

        return self::PRELUDE.<<<SH
        {$guard}
        command -v caddy >/dev/null || apt_get install --no-install-recommends caddy >/dev/null
        restart=no
        reload=no
        {$plugin}

        # Caddy reaches PHP-FPM's socket and the app's files through the www-data group.
        if ! id -nG caddy | grep -qw www-data; then asroot usermod -aG www-data caddy; restart=yes; fi

        # systemd starts Caddy again if it stops.
        dropin=/etc/systemd/system/caddy.service.d/server-kit.conf
        want=\$(printf '[Service]\nRestart=on-failure\nRestartSec=5s\nEnvironmentFile=-/etc/caddy/dns.env')
        if [ "\$(cat \$dropin 2>/dev/null)" != "\$want" ]; then
          asroot install -d /etc/systemd/system/caddy.service.d
          printf '%s\n' "\$want" | asroot tee \$dropin >/dev/null
          asroot systemctl daemon-reload
          restart=yes
        fi
        echo "step=Caddy installed, restarted by systemd if it stops"

        app={$app}
        root="\$app/public"
        if [ -L "\$app/current" ]; then root="\$app/current/public"; fi
        sock=\$(ls /run/php/php*-fpm.sock 2>/dev/null | grep -v '/php-fpm.sock\$' | sort -V | tail -1)
        if [ -z "\$sock" ] && [ -n {$hostArg} ]; then echo "error=no PHP-FPM socket in /run/php"; exit 1; fi

        {$logSetup}
        {$conflict}
        # The main Caddyfile (the same for every app on this server) and this app's site file.
        site={$siteName}
        asroot install -d -m 755 /etc/caddy/sites
        newmain=\$(mktemp); newsite=\$(mktemp); oldmain=\$(mktemp); oldsite=\$(mktemp)
        printf '%s' {$caddyfile} > "\$newmain"
        printf '%s' {$siteFile} | sed -e "s|__ROOT__|\$root|" -e "s|__SOCK__|\$sock|" > "\$newsite"
        {$manualGuard}
        chmod 644 "\$newmain" "\$newsite"
        changed=no
        asroot cp /etc/caddy/Caddyfile "\$oldmain" 2>/dev/null || true
        had=no; if [ -f "\$site" ]; then asroot cp "\$site" "\$oldsite"; had=yes; fi
        if ! asroot cmp -s "\$newmain" /etc/caddy/Caddyfile; then asroot install -m 644 "\$newmain" /etc/caddy/Caddyfile; changed=yes; fi
        if ! asroot cmp -s "\$newsite" "\$site" 2>/dev/null; then asroot install -m 644 "\$newsite" "\$site"; changed=yes; fi
        if [ "\$changed" = yes ]; then
          # The service gets the DNS token from /etc/caddy/dns.env; the check needs the same, or {env.…} is empty.
          dnsenv=\$(asroot cat /etc/caddy/dns.env 2>/dev/null || true)
          if ! out=\$(asroot runuser -u caddy -- env \$dnsenv caddy validate --adapter caddyfile --config /etc/caddy/Caddyfile 2>&1); then
            asroot install -m 644 "\$oldmain" /etc/caddy/Caddyfile
            if [ "\$had" = yes ]; then asroot install -m 644 "\$oldsite" "\$site"; else asroot rm -f "\$site"; fi
            rm -f "\$newmain" "\$newsite" "\$oldmain" "\$oldsite"
            echo "error=the new Caddy config is not valid, the old one was kept: \$(printf '%s' "\$out" | tail -1)"
            exit 1
          fi
          reload=yes
        fi
        rm -f "\$newmain" "\$newsite" "\$oldmain" "\$oldsite"
        {$tokenCleanup}

        # No certificate for the domain yet: a restart makes Caddy try again now, not
        # after its back-off (up to hours after failed tries). The site isn't working
        # without one, so the restart costs nothing.
        if [ -n {$certHost} ] && systemctl is-active -q caddy \
          && ! asroot find /var/lib/caddy/.local/share/caddy/certificates -name {$certHost}.crt 2>/dev/null | grep -q .; then
          restart=yes
          echo "step=no certificate for "{$certHost}" yet: Caddy restarted so it asks Let's Encrypt now"
        fi

        {$handover}
        asroot systemctl enable caddy >/dev/null 2>&1
        # A new group or unit setting needs a restart; a new Caddyfile only a reload (no dropped connections).
        if [ "\$restart" = yes ] || ! systemctl is-active -q caddy; then asroot systemctl restart caddy
        elif [ "\$reload" = yes ]; then asroot systemctl reload caddy
        fi
        sleep 1
        if ! systemctl is-active -q caddy; then echo "error=Caddy did not start: \$(asroot journalctl -u caddy -n 1 --no-pager -o cat 2>/dev/null)"; exit 1; fi
        if [ -n {$hostArg} ]; then
          echo "step=Caddy serves {$shownScheme}://"{$hostArg}"{$shownPort} from \$root ({$shownCert})"
        else
          echo {$idle}
        fi
        {$dnsStep}
        {$wwwStep}

        SH;
    }

    /** http://$from (on port $fromPort) answers nothing but a redirect to https://$to (on port $toPort). */
    private static function redirectFromHttp(string $from, string $to, int $fromPort = 80, int $toPort = 443): string
    {
        $at = $fromPort === 80 ? '' : ":{$fromPort}";
        $target = $toPort === 443 ? '' : ":{$toPort}";

        return <<<CADDY

        http://{$from}{$at} {
        \tredir https://{$to}{$target}{uri} permanent
        }

        CADDY;
    }

    /** Setup installs GoAccess where Caddy keeps an access log: a site, with app.access_log on. */
    public static function hasStats(Server $server): bool
    {
        return $server->app === 'laravel' && self::webServer($server) === 'caddy' && self::accessLogDays($server) !== null;
    }

    /** Where the daily summaries are kept on the server (numbers only, no addresses). */
    public const STATS_SUMMARY = '/var/lib/server-kit/stats.jsonl';

    /**
     * Stats for setup: GoAccess, and the daily summary for trends (stats --trend):
     * a script that adds each finished day's numbers to STATS_SUMMARY, run by a
     * systemd timer just after midnight UTC, and once now for the days already
     * in the log. Safe to run again.
     */
    public static function stats(?Server $server = null): string
    {
        $script = escapeshellarg(rtrim((string) file_get_contents(dirname(__DIR__, 2).'/resources/daily-stats.py')));   // rtrim: $(cat) drops the last newline
        $probes = escapeshellarg(\PaulBonnette\ServerKit\Health\Probes::json($server));   // the attack list the script counts
        $summary = self::STATS_SUMMARY;
        $unit = escapeshellarg(<<<UNIT
        # Written by server-kit (setup): changes here are replaced.
        [Unit]
        Description=server-kit: yesterday's visitor numbers from Caddy's access log (composer server stats --trend)

        [Service]
        Type=oneshot
        ExecStart=/usr/bin/python3 /usr/local/lib/server-kit/daily-stats.py /var/log/caddy/access.log {$summary}
        UNIT);
        $timer = escapeshellarg(<<<'UNIT'
        # Written by server-kit (setup): changes here are replaced.
        [Unit]
        Description=server-kit: daily visitor numbers, just after midnight UTC

        [Timer]
        OnCalendar=*-*-* 00:15:00 UTC
        Persistent=true

        [Install]
        WantedBy=timers.target
        UNIT);

        return self::goaccess().<<<SH
        command -v python3 >/dev/null || apt_get install --no-install-recommends python3 >/dev/null
        changed=no
        put() { if [ "\$(asroot cat "\$1" 2>/dev/null)" != "\$2" ]; then asroot install -d "\$(dirname "\$1")"; printf '%s\n' "\$2" | asroot tee "\$1" >/dev/null; changed=yes; fi; }
        put /usr/local/lib/server-kit/daily-stats.py {$script}
        put /usr/local/lib/server-kit/probes.json {$probes}
        put /etc/systemd/system/server-kit-stats.service {$unit}
        put /etc/systemd/system/server-kit-stats.timer {$timer}
        [ "\$changed" = yes ] && asroot systemctl daemon-reload
        asroot systemctl enable --now server-kit-stats.timer >/dev/null 2>&1
        asroot systemctl start server-kit-stats.service
        days=\$(asroot sh -c 'cat {$summary} 2>/dev/null' | grep -c . || true)
        echo "step=daily visitor numbers kept in {$summary} (no addresses), added just after midnight UTC: \$days day(s) so far (composer server stats --trend)"

        SH;
    }

    /** GoAccess, which makes the reports of composer server stats from the access log. Safe to run again. */
    public static function goaccess(): string
    {
        return self::PRELUDE.<<<'SH'
        if command -v goaccess >/dev/null; then echo 'step=GoAccess already installed (composer server stats)'
        else apt_get install --no-install-recommends goaccess >/dev/null; echo 'step=GoAccess installed: makes the reports of composer server stats'
        fi

        SH;
    }

    /** Days the site's access log is kept, or null when there is none (app.access_log). */
    public static function accessLogDays(Server $server): ?int
    {
        $log = $server->setting('app.access_log', ['keep_days' => 14]);

        return is_array($log) ? max(1, (int) ($log['keep_days'] ?? 14)) : null;
    }

    /**
     * The access log's folder (only Caddy and root can read it: it holds visitors'
     * addresses) and its daily rotation by logrotate, which deletes it after $days.
     * Caddy's own rolling goes by size only, so a quiet site would keep it forever.
     */
    public static function accessLogSetup(int $days): string
    {
        $rotate = escapeshellarg(<<<CONF
        # Written by server-kit (setup and deploy): changes here are replaced.
        /var/log/caddy/access.log {
        \tsu caddy caddy
        \tdaily
        \trotate {$days}
        \tmaxage {$days}
        \tcompress
        \tdelaycompress
        \tcopytruncate
        \tmissingok
        \tnotifempty
        }
        CONF);

        return <<<SH
        # The access log: only Caddy and root can read it, rolled daily, gone after {$days} days.
        asroot install -d -o caddy -g caddy -m 750 /var/log/caddy
        asroot chmod 640 /var/log/caddy/access.log 2>/dev/null || true
        rotate={$rotate}
        if [ "\$(asroot cat /etc/logrotate.d/server-kit-caddy 2>/dev/null)" != "\$rotate" ]; then
          printf '%s\\n' "\$rotate" | asroot tee /etc/logrotate.d/server-kit-caddy >/dev/null
          echo "step=access log /var/log/caddy/access.log, rolled daily and kept {$days} days (composer server stats)"
        fi
        SH;
    }

    /** python3 with venv and pip, git, and the project's own user and folder. The code and its virtualenv come with deploy. */
    public static function python(Server $server): string
    {
        return self::PRELUDE.<<<'SH'
        apt_get install --no-install-recommends python3 python3-venv python3-pip git >/dev/null
        echo "step=$(python3 --version) with venv and pip installed"

        SH."\n".PythonDeploy::prepare($server)."\n".self::pi($server);
    }

    /** The interfaces `raspi-config` can switch on, and its name for each. */
    public const PI_INTERFACES = ['i2c' => 'do_i2c', 'spi' => 'do_spi', '1wire' => 'do_onewire'];

    /** What setup does on a Raspberry Pi, one item per line (empty on anything else is decided on the server). */
    public static function piSummary(Server $server): array
    {
        $interfaces = self::piInterfaces($server);
        $packages = self::piPackages($server);

        return array_values(array_filter([
            'on a Raspberry Pi: logs kept on the SD card, capped at '.self::piJournalMax($server).' (journald), zram swap',
            $server->setting('pi.pi_updates', true) ? "on a Raspberry Pi: automatic updates include Raspberry Pi's own packages" : null,
            $interfaces !== [] ? 'on a Raspberry Pi: interfaces switched on: '.implode(', ', $interfaces) : null,
            $packages !== [] ? 'on a Raspberry Pi: apt packages for its hardware: '.implode(', ', $packages) : null,
        ]));
    }

    /** @return list<string> pi.interfaces that raspi-config knows: i2c, spi, 1wire */
    public static function piInterfaces(Server $server): array
    {
        $wanted = array_map('strtolower', array_map('strval', (array) $server->setting('pi.interfaces', [])));
        $unknown = array_diff($wanted, array_keys(self::PI_INTERFACES));
        if ($unknown !== []) {
            throw new \InvalidArgumentException('SERVER_KIT_n_INTERFACES: '.implode(', ', $unknown).' is not one of '.implode(', ', array_keys(self::PI_INTERFACES)).'.');
        }

        return array_values(array_unique($wanted));
    }

    /**
     * Names SERVER_KIT_n_APT_INSTALL takes for a group of packages: GPIO is what a project that reads pins,
     * I2C, SPI or a serial line needs (what Raspberry Pi's own Python examples and the sensor libraries import).
     * The I2C and SPI buses themselves are switched on separately (pi.interfaces).
     */
    public const APT_BUNDLES = [
        'GPIO' => ['python3-smbus', 'python3-serial', 'python3-rpi.gpio', 'python3-spidev'],
    ];

    /** This server's own apt packages (SERVER_KIT_n_APT_INSTALL), on a Laravel server: installed after PHP. */
    public static function aptInstall(Server $server): string
    {
        $packages = array_values(array_unique(array_map('strval', (array) $server->setting('apt_install', []))));
        if ($packages === []) {
            return '# no extra apt packages (SERVER_KIT_n_APT_INSTALL)';
        }
        foreach ($packages as $package) {
            if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
                throw new \InvalidArgumentException("'{$package}' in SERVER_KIT_n_APT_INSTALL is not an apt package name.");
            }
        }
        $list = implode(' ', array_map('escapeshellarg', $packages));

        return "apt_get install --no-install-recommends {$list} >/dev/null\necho ".escapeshellarg('step=apt packages installed: '.implode(', ', $packages));
    }

    /** @return list<string> pi.packages: apt packages for the project's hardware (python3-smbus, i2c-tools...) */
    public static function piPackages(Server $server): array
    {
        $packages = array_map('strval', [...(array) $server->setting('pi.packages', []), ...(array) $server->setting('python.apt_install', []), ...(array) $server->setting('apt_install', [])]);   // pi.packages: every Pi of the project; APT_INSTALL: this server's
        foreach ($packages as $package) {
            if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
                throw new \InvalidArgumentException("pi.packages: '{$package}' is not an apt package name.");
            }
        }

        return array_values(array_unique($packages));
    }

    /** pi.journal_max: how much of the SD card the logs may use ("100M"). */
    public static function piJournalMax(Server $server): string
    {
        $max = strtoupper(trim((string) $server->setting('pi.journal_max', '100M')));

        return preg_match('/^\d+[KMG]$/', $max) ? $max : '100M';
    }

    /**
     * The Raspberry Pi part of setup. It looks at the machine, not the type, so it does
     * nothing anywhere else: the logs stay on the SD card (so a crash or power cut leaves
     * them to read) but capped, zram swap instead of a swap file, the Raspberry Pi
     * archive in the automatic updates, and the interfaces and packages the project's
     * hardware needs. 64-bit only (SupportedOs): apt picks the build.
     */
    public static function pi(Server $server): string
    {
        $max = self::piJournalMax($server);
        $interfaces = self::piInterfaces($server);
        $packages = self::piPackages($server);
        if (in_array('i2c', $interfaces, true)) {
            $packages = array_values(array_unique([...$packages, 'i2c-tools']));
        }
        $packageList = implode(' ', $packages);
        $journal = escapeshellarg("# Written by server-kit (setup): changes here are replaced.\n[Journal]\nStorage=persistent\nSystemMaxUse={$max}\nRuntimeMaxUse=30M\nMaxRetentionSec=1month\nRateLimitIntervalSec=30s\nRateLimitBurst=2000\n");
        $updates = $server->setting('pi.pi_updates', true)
            ? escapeshellarg("// Written by server-kit (setup): Raspberry Pi's own packages (kernel, firmware) update too.\nUnattended-Upgrade::Origins-Pattern:: \"origin=Raspberry Pi Foundation,codename=\${distro_codename}\";\n")
            : null;
        $updateStep = $updates === null ? '' : <<<SH
        printf '%s' {$updates} | asroot tee /etc/apt/apt.conf.d/52server-kit-raspberrypi >/dev/null
        echo "step=automatic updates include the Raspberry Pi archive"
        SH;
        $interfaceSteps = '';
        foreach ($interfaces as $name) {
            $do = self::PI_INTERFACES[$name];
            $interfaceSteps .= <<<SH

            if command -v raspi-config >/dev/null; then
              # get_x prints 0 when it is on, 1 when it is off
              if [ "\$(asroot raspi-config nonint get_{$name} 2>/dev/null)" != "0" ]; then
                asroot raspi-config nonint {$do} 0 && asroot touch /var/run/reboot-required
                echo "step={$name} switched on (a reboot makes it take effect)"
              else
                echo "step={$name} already on"
              fi
            else
              echo "step=! raspi-config is not installed: switch {$name} on by hand"
            fi
            SH;
        }
        $install = $packageList === '' ? '' : <<<SH

        apt_get install --no-install-recommends {$packageList} >/dev/null
        echo "step=hardware packages installed ({$packageList})"
        SH;

        return "\n".<<<SH
        if grep -qs 'Raspberry Pi' /proc/device-tree/model; then
          echo "step=Raspberry Pi: \$(tr -d '\\0' </proc/device-tree/model), \$(dpkg --print-architecture)"
        SH."\n".<<<SH
          asroot install -d -m 755 /etc/systemd/journald.conf.d /var/log/journal
          printf '%s' {$journal} | asroot tee /etc/systemd/journald.conf.d/server-kit.conf >/dev/null
          asroot systemctl restart systemd-journald
          echo "step=logs kept on the SD card, capped at {$max}"

          if swapon --show=NAME --noheadings 2>/dev/null | grep -q zram; then
            echo "step=zram swap already on"
          else
            apt_get install --no-install-recommends systemd-zram-generator >/dev/null
            asroot install -d -m 755 /etc/systemd/zram-generator.conf.d
            printf '[zram0]\\nzram-size = ram / 2\\n' | asroot tee /etc/systemd/zram-generator.conf.d/server-kit.conf >/dev/null
            asroot systemctl daemon-reload
            asroot systemctl start systemd-zram-setup@zram0.service >/dev/null 2>&1 || true
            echo "step=zram swap set up (compressed swap in RAM, so the SD card isn't worn out)"
          fi
        SH."\n".$updateStep.$interfaceSteps.$install."\nfi\n";
    }

    /** How many queue workers setup runs (app.queue_workers) and what each runs (app.queue_command). */
    public static function queueWorkers(Server $server): int
    {
        return max(0, (int) $server->setting('app.queue_workers', 0));
    }

    /**
     * The worker's artisan command: app.queue_command, with --queue=<app.queues> added
     * when queues are named (and the command names none itself). No queues: the
     * connection's own default queue (usually 'default', or DB_QUEUE / REDIS_QUEUE).
     */
    public static function queueCommand(Server $server): string
    {
        $command = trim((string) $server->setting('app.queue_command', 'queue:work --sleep=3 --tries=3 --max-time=3600'));
        if (! preg_match('~^[A-Za-z0-9:=,._ -]+$~', $command)) {
            throw new \InvalidArgumentException("app.queue_command '{$command}' can only be an artisan command with options (letters, digits, : = , . _ -).");
        }
        $queues = self::queueNames($server->setting('app.queues'));
        if ($queues !== [] && str_starts_with($command, 'queue:work') && ! str_contains($command, '--queue')) {
            $command = preg_replace('/^queue:work/', 'queue:work --queue='.implode(',', $queues), $command);
        }

        return $command;
    }

    /**
     * Queue names from 'high,default' or ['high', 'default'], highest priority first.
     *
     * @return list<string>
     */
    public static function queueNames(mixed $queues): array
    {
        $names = array_values(array_unique(array_filter(array_map('trim', is_array($queues) ? $queues : explode(',', (string) $queues)), fn ($q) => $q !== '')));
        foreach ($names as $name) {
            if (! preg_match('~^[A-Za-z0-9_.-]+$~', (string) $name)) {
                throw new \InvalidArgumentException("queue name '{$name}' can only have letters, digits and . _ -");
            }
        }

        return $names;
    }

    /**
     * The queue workers (app.queue_workers of them): systemd services
     * server-kit-queue@1..n running `php artisan <app.queue_command>` as the app
     * user with UMask 0007, so the logs and caches they write stay writable for
     * PHP-FPM too. Restarted when they stop: `queue:restart` at each deploy makes
     * them pick up the new code. Before the first deploy they wait for the app.
     * Workers above the number (and all, at 0) are stopped and removed.
     */
    private static function queueWorkersScript(Server $server): string
    {
        $count = self::queueWorkers($server);
        if ($count > 0 && ! preg_match('~^/[A-Za-z0-9._/@+-]+$~', (string) $server->path)) {
            return "echo 'error=queue workers need an app folder path of letters, digits and . _ / @ + - only'; exit 1";
        }
        $path = (string) $server->path;
        $unit = implode("\n", [
            '# Written by server-kit (setup): changes here are replaced.',
            '[Unit]',
            "Description=Laravel queue worker %i of {$server->name} (server-kit)",
            'After=network-online.target postgresql.service mysql.service mariadb.service',
            'Wants=network-online.target',
            'StartLimitIntervalSec=0',
            '',
            '[Service]',
            'User='.self::appUser($server),
            'Group=www-data',
            '# Files it writes (logs, caches) stay writable for PHP-FPM.',
            'UMask=0007',
            "ExecStart=/bin/sh -c \"cd {$path}/current 2>/dev/null || cd {$path}; [ -f artisan ] || { sleep 60; exit 1; }; exec php artisan ".($count > 0 ? self::queueCommand($server) : 'queue:work')."\"",
            'Restart=always',
            'RestartSec=5',
            '',
            '[Install]',
            'WantedBy=multi-user.target',
        ]);
        $unitArg = escapeshellarg($unit);
        $q = "server-kit-queue-{$server->name}";   // each app has its own workers

        return <<<SH
        n={$count}
        unit=/etc/systemd/system/{$q}@.service
        ours() { { systemctl list-units --all --plain --no-legend '{$q}@*.service' | awk '{print \$1}'; ls /etc/systemd/system/*.wants/ 2>/dev/null | grep '^{$q}@'; } | sort -u; }
        # From before apps had their own workers: one set named server-kit-queue@N. This app's now start below.
        for u in \$(systemctl list-units --all --plain --no-legend 'server-kit-queue@*.service' | awk '{print \$1}'); do asroot systemctl disable -q --now "\$u"; echo "step=old queue worker \$u replaced by {$q}@N"; done
        if [ -f /etc/systemd/system/server-kit-queue@.service ]; then asroot rm -f /etc/systemd/system/server-kit-queue@.service; asroot systemctl daemon-reload; fi
        if [ "\$n" -gt 0 ]; then
          changed=no
          if [ "\$(cat "\$unit" 2>/dev/null)" != {$unitArg} ]; then
            printf '%s\n' {$unitArg} | asroot tee "\$unit" >/dev/null
            asroot systemctl daemon-reload
            changed=yes
          fi
          for i in \$(seq 1 "\$n"); do
            asroot systemctl enable -q "{$q}@\$i.service"
            if [ "\$changed" = yes ]; then asroot systemctl restart "{$q}@\$i.service"; else asroot systemctl start "{$q}@\$i.service"; fi
          done
          echo "step=\$n queue worker\$( [ "\$n" = 1 ] || echo s) as \$a ({$q}@1..\$n, UMask 0007, restarted at each deploy)"
        fi
        for u in \$(ours); do
          i=\${u#{$q}@}; i=\${i%.service}
          case "\$i" in ''|*[!0-9]*) continue ;; esac
          if [ "\$i" -gt "\$n" ]; then asroot systemctl disable -q --now "\$u"; echo "step=queue worker \$i stopped and removed (app.queue_workers is \$n)"; fi
        done
        if [ "\$n" = 0 ] && [ -f "\$unit" ]; then asroot rm -f "\$unit"; asroot systemctl daemon-reload; fi
        SH;
    }

    /**
     * Owners and modes for Laravel's writable folders (run with sudo, after each deploy
     * and by setup). The app user and PHP-FPM (www-data) must both write everything:
     *  - storage: owned by www-data. Blade sets a compiled view's time with touch(),
     *    which only the file's owner may do, so views compiled by `artisan optimize`
     *    (as the app user) are handed to www-data.
     *  - bootstrap/cache: owned by the app user, who writes it during a deploy.
     *  - group www-data everywhere, folders 2770 (setgid: new files keep the group),
     *    files 0660. Nothing for anyone else: logs can hold secrets.
     * Only what is different changes. No sticky bit: each side deletes the other's files.
     */
    public static function storagePermissions(Server $server): string
    {
        return self::PRELUDE.self::permissionsScript($server);
    }

    private static function permissionsScript(Server $server): string
    {
        $path = escapeshellarg((string) $server->path);
        $user = escapeshellarg(self::appUser($server));

        return <<<SH
        (
          set -o pipefail   # a chown or chmod that fails stops setup or the deploy
          d={$path}; a={$user}
          [ -d "\$d/current" ] && d="\$d/current"
          if ! asroot test -d "\$d/storage" || ! asroot test -d "\$d/bootstrap"; then echo "step=storage permissions: no app there yet"; exit 0; fi
          cd "\$d"
          asroot install -d -o www-data -g www-data -m 2770 storage/framework/cache storage/framework/sessions storage/framework/views storage/logs
          asroot install -d -o "\$a" -g www-data -m 2770 bootstrap/cache
          n=\$( {
            asroot find storage \\( ! -user www-data -o ! -group www-data \\) -print -exec chown -h www-data:www-data {} +
            asroot find bootstrap/cache \\( ! -user "\$a" -o ! -group www-data \\) -print -exec chown -h "\$a":www-data {} +
            asroot find storage bootstrap/cache -type d ! -perm 2770 -print -exec chmod 2770 {} +
            asroot find storage bootstrap/cache -type f ! -perm 0660 -print -exec chmod 0660 {} +
          } | wc -l )
          echo "step=storage permissions: storage www-data, bootstrap/cache \$a, group www-data, 2770/0660 (\$( [ "\$n" = 0 ] && echo 'already right' || echo "\$n fixed"))"
        )
        SH;
    }

    /** Install ufw when it's missing (setup without the base), leaving it switched off. */
    public static function ufw(): string
    {
        return self::PRELUDE.<<<'SH'
        if command -v ufw >/dev/null 2>&1; then
          echo "step=ufw already installed"
        else
          apt_get update >/dev/null
          apt_get install --no-install-recommends ufw >/dev/null
          echo "step=ufw installed"
        fi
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

    /**
     * Is another site already serving this app's domain and port on the server? Read straight from
     * the server's Caddy files (the other server-kit sites, and any Caddyfile that isn't ours) and nginx's
     * (sites-enabled, conf.d). The usual cause: an alias changed in .env, so the old alias's site file is
     * still there and the app would run twice. Stops with what to do. Safe to run any time; changes nothing.
     */
    public static function siteCheck(Server $server): string
    {
        return self::PRELUDE.self::siteConflictScript($server);
    }

    private static function siteConflictScript(Server $server): string
    {
        $host = self::siteHost($server);
        if ($server->app !== 'laravel' || $host === '' || ! preg_match('/^[a-z0-9.-]+$/', $host)) {
            return '';
        }
        $script = <<<'SH'
        host=__HOST__; port=__PORT__; own=__OWN__; nginxown=__NGINXOWN__; me=__ME__; mine=__APP__
        other=
        covers() {
          awk -v host="$host" -v port="$port" '
            /^[^ \t#}(][^{]*\{[ \t]*$/ {
              line = $0; sub(/[ \t]*\{[ \t]*$/, "", line); n = split(line, a, /[ ,\t]+/)
              for (i = 1; i <= n; i++) {
                x = tolower(a[i]); if (x == "") continue; p = 443
                if (index(x, "http://") == 1) { p = 80; x = substr(x, 8) } else if (index(x, "https://") == 1) { x = substr(x, 9) }
                if (match(x, /:[0-9]+$/)) { p = substr(x, RSTART + 1) + 0; x = substr(x, 1, RSTART - 1) }
                if (x == host && p == port) found = 1
              }
            }
            END { exit found ? 0 : 1 }' "$1"
        }
        # Only a web server that is installed counts: what a removed one left behind is just its settings.
        if command -v caddy >/dev/null; then
          for f in /etc/caddy/sites/*.caddy; do
            [ -f "$f" ] && [ "$f" != "$own" ] && covers "$f" && { other="$f"; break; }
          done
        fi
        # A Caddyfile that isn't ours (ours only imports the site files).
        main=/etc/caddy/Caddyfile
        if [ -z "$other" ] && command -v caddy >/dev/null && [ -f "$main" ] && ! grep -q 'Written by server-kit' "$main" && covers "$main"; then other="$main"; fi
        if [ -z "$other" ] && command -v nginx >/dev/null; then
          for f in /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*.conf; do
            [ -f "$f" ] || continue
            [ "$f" = "$nginxown" ] && continue
            conf=$(grep -v '^[[:space:]]*#' "$f")
            if printf '%s\n' "$conf" | grep -qE "server_name[^;]*[[:space:]]$host[[:space:];]" && printf '%s\n' "$conf" | grep -qE "listen[^;]*\b$port\b"; then other="$f"; break; fi
          done
        fi
        # Another server-kit site ($name): this very app under an old alias, or really another one?
        taken() {
          if grep -qF -e "root * $mine/public" -e "root * $mine/current/public" -e "root $mine/public;" -e "root $mine/current/public;" "$other"; then
            echo "oldname=$name"
            echo "error=$shown is this same app, called '$name' on the server and '$me' in .env. Give it the new name there too: composer server rename --old=$name --new=$me  (the database and files stay; or change SERVER_KIT_n_ALIAS in .env back to $name)"
          else
            echo "error=$shown is already served by '$name' on this server ($other). If you changed SERVER_KIT_n_ALIAS in .env, change it back to $name. To drop the old site instead: composer server run --server=$me -- sudo rm $other  (removes only its web server settings, not its files or database; then run this again)"
          fi
        }
        if [ -n "$other" ]; then
          shown="$host"; [ "$port" = 443 ] || shown="$host:$port"
          case "$other" in
            /etc/nginx/conf.d/server-kit-*.conf)
              name=$(basename "$other" .conf); name=${name#server-kit-}
              taken ;;
            /etc/caddy/sites/*)
              name=$(basename "$other" .caddy)
              taken ;;
            *) echo "error=$shown is already served by $other, which server-kit didn't write. Remove it from there, or give this app another domain or :PORT" ;;
          esac
          exit 1
        fi
        SH;

        return strtr($script, [
            '__HOST__' => escapeshellarg($host),
            '__PORT__' => escapeshellarg((string) self::sitePort($server)),
            '__OWN__' => escapeshellarg("/etc/caddy/sites/{$server->name}.caddy"),
            '__NGINXOWN__' => escapeshellarg("/etc/nginx/conf.d/server-kit-{$server->name}.conf"),
            '__ME__' => escapeshellarg($server->name),
            '__APP__' => escapeshellarg((string) $server->path),
        ])."\n";
    }

    /** The port this app is served on: the :PORT at the end of its URL (shop.example.com:4430); 80 for http://, else 443. */
    public static function sitePort(Server $server): int
    {
        return self::urlPort($server->url) ?? (str_starts_with((string) $server->url, 'http://') ? 80 : 443);
    }

    /** The :PORT after the host of a URL (shop.example.com:4430, https://pi.local:8080/x), or null. With :80,443 it is 443. */
    public static function urlPort(?string $url): ?int
    {
        if ($url === null || preg_match('#^(?:[a-z][a-z0-9+.-]*://)?[^/:@]+:(\d+)(?:,(\d+))?(?:/|$)#i', trim($url), $m) !== 1) {
            return null;
        }

        return isset($m[2]) && $m[2] !== '' ? (int) $m[2] : (int) $m[1];
    }

    /** Is this site plain http (no certificate)? That is what http:// at the start of its URL says. */
    public static function isPlain(Server $server): bool
    {
        return str_starts_with((string) $server->url, 'http://');
    }

    /**
     * What a URL in .env means. https:// is implied when missing and :443 when there is no port; http:// is plain
     * (no certificate) on the port it names (80 if none). Two ports, :80,443, are an unencrypted port that forwards
     * to the encrypted one after it (the scheme typed doesn't matter); without them port 80 stays closed.
     * Port 80 alone can't have a certificate, and 443 can't be plain.
     *
     * @return array{url: string, plain: bool, port: int, forward: ?int} forward: the port that forwards to the site
     */
    public static function parseUrl(string $url): array
    {
        $url = rtrim(trim($url), '/');
        if (preg_match('#^(?:(https?)://)?([^/:@\s]+)(?::(\d+)(?:,(\d+))?)?$#i', $url, $m) !== 1) {
            throw new InvalidArgumentException("'{$url}' isn't a web address. Write it like example.com, example.com:4430 or http://example.com:80.");
        }
        $scheme = strtolower($m[1] ?? '') ?: 'https';
        $host = strtolower($m[2]);
        $first = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
        $second = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : null;
        foreach ([$first, $second] as $p) {
            if ($p !== null && ($p < 1 || $p > 65535)) {
                throw new InvalidArgumentException("port {$p} in '{$url}': a port is 1 to 65535.");
            }
        }
        if ($second !== null) {
            // The first port is unencrypted and forwards to the second, which is encrypted: the scheme typed doesn't change that.
            if ($first === $second) {
                throw new InvalidArgumentException("'{$url}' has the same port twice. The first port forwards to the second, so they differ: {$host}:80,443.");
            }
            if ($first === 443 || $second === 80) {
                throw new InvalidArgumentException("'{$url}': with two ports the first is unencrypted and forwards to the second, which is encrypted. Port ".($first === 443 ? '443 is encrypted, so it goes second' : "80 can't have a certificate, so it goes first").": {$host}:80,443.");
            }

            return ['url' => "https://{$host}".($second === 443 ? '' : ":{$second}"), 'plain' => false, 'port' => $second, 'forward' => $first];
        }
        if ($scheme === 'http') {
            if ($first === 443) {
                throw new InvalidArgumentException("'{$url}': port 443 is for https, and http:// is plain. Write {$host} (https on 443), or http://{$host}:80 (plain http on 80), or {$host}:80,443 (https on 443 with port 80 forwarding to it).");
            }
            $port = $first ?? 80;

            return ['url' => "http://{$host}".($first !== null ? ":{$first}" : ''), 'plain' => true, 'port' => $port, 'forward' => null];
        }
        if ($first === 80) {
            throw new InvalidArgumentException("'{$url}': port 80 can't have a certificate. For plain http write http://{$host}:80. For a site on https that port 80 forwards to, write {$host}:80,443.");
        }
        $port = $first ?? 443;

        return ['url' => "https://{$host}".($port === 443 ? '' : ":{$port}"), 'plain' => false, 'port' => $port, 'forward' => null];
    }

    /** https://example.com, https://example.com:4430 or http://example.com. */
    public static function siteUrl(Server $server): string
    {
        $port = self::sitePort($server);
        $plain = self::isPlain($server);

        return ($plain ? 'http' : 'https').'://'.self::siteHost($server).(($plain ? $port === 80 : $port === 443) ? '' : ":{$port}");
    }

    /**
     * Why $server can't share its host with the other apps there, or null. Apps on one host need their
     * own folder, their own domain and port, and certificates come over 443: some app must serve it.
     *
     * @param  array<string, Server>  $all
     */
    public static function hostProblem(Server $server, array $all): ?string
    {
        if (($problem = Software::problem($server)) !== null) {
            return $problem;
        }

        // One Python project per machine, so that separate projects can't interfere with each other over the GPIO pins
        // and buses. Programs that share the hardware go in one project, which has to coordinate them itself.
        if ($server->app === 'python') {
            foreach ($all as $other) {
                if ($other->name !== $server->name && $other->host === $server->host && $other->app === 'python') {
                    return "{$server->name} and {$other->name} are both Python servers on {$server->host}: a Pi runs one Python project, so that projects don't interfere with each other on the GPIO pins. Remove one of them from .env; to run its programs here too, move them into the other project's systemd folder.";
                }
            }

            return null;
        }
        if ($server->app !== 'laravel') {
            return null;
        }
        if (($problem = self::dnsProblem($server)) !== null) {
            return $problem;
        }
        $port = self::sitePort($server);
        $mine = ['host' => self::siteHost($server)];
        $same = array_filter($all, fn (Server $o) => $o->name !== $server->name && $o->host === $server->host && $o->app === 'laravel');
        foreach ($same as $other) {
            if (self::dnsChallenge($other) !== null && self::dnsChallenge($server) !== null && $other->setting('app.dns_token') !== $server->setting('app.dns_token')) {
                return "{$server->name} and {$other->name} are both on {$server->host} but have different DNS tokens, and the web server there keeps one. Give both the same token (one that can edit the zones of both domains): composer server edit {$server->name} --dns-token=THE_TOKEN";
            }
            if ($other->path !== null && $other->path === $server->path) {
                return "{$server->name} and {$other->name} would both put their app in {$server->path}: their sources have the same name. Rename one project, or give one its own folder: SERVER_KIT_n_PATH=/var/www/NAME.";
            }
            if (self::sitePort($other) === $port && self::siteHost($other) === $mine['host'] && $mine['host'] !== '') {
                return "{$server->name} and {$other->name} are both {$mine['host']} on port {$port}. Give one a different :PORT at the end of its SERVER_KIT_n_URL (443 if none).";
            }
        }
        if (self::webServer($server) === 'nginx') {
            if ($server->setting('app.http_redirect', false)) {
                return "{$server->name} is an nginx server: it serves port 443 only, with port 80 closed. Remove the forwarding port from its SERVER_KIT_n_URL (write just the domain).";
            }
            if ($port !== 443) {
                return "{$server->name} is an nginx server: it serves port 443 only. Remove :{$port} from its SERVER_KIT_n_URL.";
            }
            if (self::siteHost($server) !== '' && self::dnsChallenge($server) === null) {
                return "{$server->name} is an nginx server, and nginx gets certificates only through a DNS provider (so that no port but 443 is open). Run: composer server edit {$server->name} --dns=cloudflare --dns-token=THE_TOKEN";
            }
        }
        if (($problem = \PaulBonnette\ServerKit\Setup\BasicAuth::problem($server)) !== null) {
            return $problem;
        }
        if (self::webServer($server) === 'caddy' && in_array('nginx-mainline', (array) $server->setting('software_use', []), true)) {
            return "{$server->name} is a Caddy server, and the nginx-mainline software recipe would put nginx beside it: both want port 443. Take it out (composer server edit {$server->name} --software=...), or make this a laravel-nginx server.";
        }
        if ($port !== 443 && $port !== 80 && self::siteHost($server) !== '' && self::dnsChallenge($server) === null) {
            foreach ([$server, ...$same] as $o) {
                if (self::sitePort($o) === 443) {
                    return null;
                }
            }

            return "No app on {$server->host} uses port 443, and that's where Let's Encrypt checks the domain. Remove :{$port} from one SERVER_KIT_n_URL (443 is the default).";
        }

        return null;
    }

    /** The DNS provider this app's certificate is got through (a key of DNS_PROVIDERS), or null: Let's Encrypt over port 443. */
    public static function dnsChallenge(Server $server): ?string
    {
        $provider = strtolower(trim((string) $server->setting('app.dns', '')));

        return isset(self::DNS_PROVIDERS[$provider]) ? $provider : null;
    }

    /**
     * A Caddy site whose domain points only at private addresses, with no DNS provider for its certificate: Let's
     * Encrypt can't reach the server, so no certificate would ever come. Said before anything runs, with the fix.
     */
    public static function reachProblem(Server $server): ?string
    {
        if ($server->app !== 'laravel' || self::webServer($server) !== 'caddy' || self::isPlain($server) || Reach::decided($server)
            || ! $server->setting('app.dns_check', true) || ($host = self::siteHost($server)) === '') {
            return null;
        }
        $addresses = Dns::resolve($host);
        if ($addresses === null || ! Dns::onlyPrivate($addresses)) {
            return null;
        }

        return "{$host} points at a private address (".implode(', ', $addresses)."), so Let's Encrypt can't reach {$server->name}, and SERVER_KIT_n_DNS isn't set in .env: no way to get a certificate yet. "
            ."Run: composer server deploy {$server->name}  (and answer the question about the certificate: 1 Cloudflare DNS, 2 manual DNS, 0 skip). Or serve it as plain http: composer server edit {$server->name} --url=http://{$host}:80";
    }

    /** What is wrong with SERVER_KIT_n_DNS and its token, in plain words, or null. */
    public static function dnsProblem(Server $server): ?string
    {
        $provider = strtolower(trim((string) $server->setting('app.dns', '')));
        $token = (string) $server->setting('app.dns_token', '');
        $name = $server->name;
        if ($provider === '' && $token === '') {
            return null;
        }
        if ($provider === '') {
            return "{$name} has a DNS token in .env but no SERVER_KIT_n_DNS saying which provider it is for. Run: composer server edit {$name} --dns=cloudflare";
        }
        if (in_array($provider, ['manual', 'none'], true)) {
            return $token === '' ? null : "{$name} has a DNS token in .env but its SERVER_KIT_n_DNS is {$provider}, which doesn't use one. Run: composer server edit {$name} --dns=cloudflare  (or remove the token: composer server edit {$name} --dns-token=-)";
        }
        if (! isset(self::DNS_PROVIDERS[$provider])) {
            return "{$name}: the DNS provider '{$provider}' isn't supported (cloudflare is). To go back to certificates over port 443, run: composer server edit {$name} --dns=-";
        }
        $label = self::DNS_PROVIDERS[$provider]['name'];
        if ($token === '') {
            return "{$name} gets its certificate through {$label}'s DNS but has no token. In {$label}: My Profile → API Tokens → Create Token, with Zone → Zone → Read and Zone → DNS → Edit for the domain's zone. Then run: composer server edit {$name} --dns-token=THE_TOKEN";
        }
        if (! preg_match('/^[A-Za-z0-9_-]{20,100}$/', $token)) {
            return "The {$label} token for {$name} doesn't look like one (letters, digits, - and _ only, no spaces or quotes). Copy it again from {$label}, then run: composer server edit {$name} --dns-token=THE_TOKEN";
        }

        return null;
    }

    /**
     * Caddy with the DNS provider's plugin. Debian's Caddy has none, so Caddy's own build service makes one
     * with it, kept beside Debian's (dpkg-divert and update-alternatives, as Caddy's documentation says), so
     * `apt upgrade` doesn't put the plain one back. Made again when Debian's Caddy gets newer than it.
     */
    private static function caddyPlugin(string $provider): string
    {
        return strtr(<<<'SH'
        command -v curl >/dev/null || apt_get install --no-install-recommends curl >/dev/null
        caddy_version() { "$1" version 2>/dev/null | awk '{print $1}' | sed 's/^v//'; }
        need=no
        if ! caddy list-modules 2>/dev/null | grep -qx '__MODULE__'; then need=yes
        elif [ -x /usr/bin/caddy.default ] && dpkg --compare-versions "$(caddy_version /usr/bin/caddy)" lt "$(caddy_version /usr/bin/caddy.default)"; then need=yes
        fi
        if [ "$need" = yes ]; then
          arch=$(dpkg --print-architecture)
          case "$arch" in amd64|arm64) ;; *) echo "error=no Caddy with the __NAME__ plugin is built for $arch: use certificates over port 443 instead (composer server edit __ME__ --dns=-)"; exit 1 ;; esac
          tmp=$(mktemp)
          if ! curl -fsSL -m 300 -o "$tmp" "https://caddyserver.com/api/download?os=linux&arch=$arch&p=__PACKAGE__"; then
            rm -f "$tmp"; echo "error=couldn't download Caddy with the __NAME__ plugin from caddyserver.com: check that the server can reach it, then run this again"; exit 1
          fi
          chmod 755 "$tmp"
          if ! "$tmp" list-modules 2>/dev/null | grep -qx '__MODULE__'; then rm -f "$tmp"; echo "error=the Caddy downloaded has no __NAME__ plugin"; exit 1; fi
          if [ ! -e /usr/bin/caddy.default ]; then asroot dpkg-divert --divert /usr/bin/caddy.default --rename /usr/bin/caddy >/dev/null; fi
          asroot install -m 755 "$tmp" /usr/bin/caddy.custom; rm -f "$tmp"
          asroot update-alternatives --install /usr/bin/caddy caddy /usr/bin/caddy.default 10 >/dev/null
          asroot update-alternatives --install /usr/bin/caddy caddy /usr/bin/caddy.custom 50 >/dev/null
          restart=yes
          echo "step=Caddy with the __NAME__ plugin installed (Debian's own Caddy is kept beside it)"
        else
          echo "step=Caddy has the __NAME__ plugin"
        fi
        SH, [
            '__MODULE__' => self::DNS_PROVIDERS[$provider]['module'],
            '__PACKAGE__' => self::DNS_PROVIDERS[$provider]['package'],
            '__NAME__' => self::DNS_PROVIDERS[$provider]['name'],
            '__ME__' => '$SERVER',
        ]);
    }

    /** The token in a file only root and Caddy can read; systemd gives it to Caddy as a variable. */
    private static function dnsToken(Server $server, string $provider): string
    {
        $variable = escapeshellarg(self::DNS_PROVIDERS[$provider]['variable']);
        $token = escapeshellarg((string) $server->setting('app.dns_token'));
        $file = self::DNS_TOKEN_FILE;
        $name = self::DNS_PROVIDERS[$provider]['name'];

        return <<<SH
        newtoken=\$(mktemp)
        printf '%s=%s\n' {$variable} {$token} > "\$newtoken"
        if ! asroot cmp -s "\$newtoken" {$file} 2>/dev/null || [ "\$(asroot stat -c '%a %U:%G' {$file} 2>/dev/null)" != "640 root:caddy" ]; then
          asroot install -d -m 755 /etc/caddy
          asroot install -m 640 -o root -g caddy "\$newtoken" {$file}
          restart=yes
          echo "step=the {$name} token is in {$file} (only root and Caddy can read it)"
        fi
        rm -f "\$newtoken"
        SH;
    }

    /** The domain Caddy serves, from SERVER_KIT_n_URL ('' when none). */
    public static function siteHost(Server $server): string
    {
        return $server->url !== null ? strtolower((string) parse_url(str_contains($server->url, '://') ? $server->url : "https://{$server->url}", PHP_URL_HOST)) : '';   // example.com or https://example.com
    }

    /**
     * The www. counterpart that redirects to $host: www.example.com for example.com,
     * example.com for www.example.com, and none for other subdomains (app.example.com).
     */
    public static function alias(string $host): ?string
    {
        if (str_starts_with($host, 'www.')) {
            return substr_count($host, '.') === 2 ? substr($host, 4) : null;
        }

        return substr_count($host, '.') === 1 ? "www.{$host}" : null;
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
        if (($driver = Database::phpPackage($server)) !== null) {
            $packages[] = $driver;
        }
        // spatie/laravel-backup zips what it dumps, and dumps SQLite with the sqlite3 program.
        if (Backups::spatie(Backups::folder($server))) {
            array_push($packages, 'php-zip', 'sqlite3');   // (php-zip is standard; said again in case a project dropped it)
        }

        return array_values(array_unique($packages));
    }
}
