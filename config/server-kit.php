<?php

use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Servers\ServerList;

/*
|--------------------------------------------------------------------------
| server-kit (WORK IN PROGRESS: do not use on servers you care about yet)
|--------------------------------------------------------------------------
|
| server-kit, because AI: bots try every server for every mistake, so check
| every server before they do.
|
| The standard: every setting, with its standard value. This file stays in
| the package. Your project's config/server-kit.php holds only what it changes
| (`composer server config` writes a short one), so new checks, types and
| fixes arrive with `composer update`, with nothing to copy.
|
| Each server in .env names a type (SERVER_KIT_1_TYPE=laravel-caddy) and gets
| that type's services and checks. A service's ports are opened in the
| firewall for every server that runs it.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Servers
    |--------------------------------------------------------------------------
    | Read from .env:
    |   SERVER_KIT_1_ALIAS=production      SERVER_KIT_1_HOST=203.0.113.9
    |   SERVER_KIT_1_USER=deploy           SERVER_KIT_1_PORT=22
    |   SERVER_KIT_1_SOURCE=~/app         SERVER_KIT_1_URL=https://example.com
    |   SERVER_KIT_1_TYPE=laravel-caddy    SERVER_KIT_1_TAGS=web,production
    |   (a type from 'types' below; without one, laravel-caddy)
    |   SERVER_KIT_1_IDENTITY=~/.ssh/id_ed25519   (optional key file)
    |   SERVER_KIT_1_DB_PASSWORD=...       (optional; otherwise random, made on the server)
    |   SERVER_KIT_1_QUEUE_WORKERS=2       SERVER_KIT_1_QUEUES=high,default   (optional)
    | The alias is lowercase letters and digits, starting with a letter: the app's
    | database is named after it, and its user is {alias}_user.
    | You can also list servers here directly, keyed by name, with the same
    | keys in lower case: 'web2' => ['host' => '...', 'type' => 'laravel-website'].
    */
    'servers' => class_exists(ServerList::class) ? ServerList::fromEnv() : [],   // server-kit is a dev package: absent on the server

    /*
    |--------------------------------------------------------------------------
    | Types: what each kind of server runs
    |--------------------------------------------------------------------------
    | A server's type is SERVER_KIT_n_TYPE in .env. A type has:
    |   'about'      => what it is for, in a few words
    |   'supported'  => false: planned, not ready. setup and deploy refuse it;
    |                   health still runs, since checks only read a server
    |   'app'        => what deploy and setup do: 'laravel', 'python' or null (none)
    |   'services'   => systemd units that must be running ('services' below opens their ports)
    |   'check_list' => which list of health checks ('check_lists' below)
    |   'user'       => optional: the login user, instead of security.user
    |   'jobs'       => optional: timer-started services and their most allowed age
    |   'like'       => optional: start from another type, and change only what differs
    */
    'types' => [
        'laravel-caddy' => [
            'about' => 'Laravel behind Caddy over HTTPS: medium to heavy load websites',
            'supported' => true,
            'app' => 'laravel',
            'services' => ['ssh', 'caddy', 'php*-fpm', 'cron'],
            'check_list' => 'laravel',
        ],
        'laravel-nginx' => [
            'about' => 'Laravel behind nginx: high-volume websites',
            'supported' => false,
            'app' => 'laravel',
            'services' => ['ssh', 'nginx', 'php*-fpm', 'cron'],
            'check_list' => 'laravel',
        ],
        // Named like a Laravel type's implicit Ubuntu: the platform first. No port opens but SSH.
        'pi-python' => [
            'about' => 'Python on a Raspberry Pi: sensors that push data out, no port open but SSH',
            'supported' => true,
            'app' => 'python',
            'services' => ['ssh', 'cron'],
            'check_list' => 'python',
        ],
        // The same, with a browser page: port 80 (plain HTTP), open to the addresses in SSH_FROM.
        'pi-python-http' => [
            'about' => 'Python on a Raspberry Pi with a browser page on port 80 (for your SSH_FROM addresses)',
            'supported' => true,
            'app' => 'python',
            'services' => ['ssh', 'http', 'cron'],
            'check_list' => 'python',
        ],
        // Receives the backups your other servers push to it, and rotates them. Sources may only add files (SFTP).
        'sftp-backup' => [
            'about' => 'A backup vault: other servers push backups to it over SFTP; it keeps them and rotates them, and nothing can delete them from outside',
            'supported' => true,
            'app' => 'vault',
            'services' => ['ssh', 'vault'],
            'check_list' => 'vault',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Services: the ports each one opens
    |--------------------------------------------------------------------------
    | 'port/proto' => who may connect: 'any', 'admin' (SERVER_KIT_SSH_FROM), a
    | name from firewall.sources, an IP address or range, or a list of them.
    | 'from:to' is a range, and no /proto means both tcp and udp. A service that
    | opens nothing (php*-fpm, cron, your own programs) needn't be listed.
    */
    'services' => [
        'ssh' => ['22/tcp' => 'admin'],
        // The website. Port 80 is opened too, only to redirect to https (app.http_redirect).
        'caddy' => ['443/tcp' => 'any'],
        // HTTPS only, like Caddy: certificates come from Let's Encrypt's DNS challenge, so port 80 stays closed.
        'nginx' => ['443/tcp' => 'any'],
        // A Pi's browser page: plain HTTP, so only from who may SSH in (SERVER_KIT_SSH_FROM, or SERVER_KIT_n_SSH_FROM).
        'http' => ['80/tcp' => 'admin'],
        // A backup vault's SFTP port: only the servers that push to it (their SERVER_KIT_n_BACKUP_TO names it). SSH stays 'admin'.
        'vault' => ['2222/tcp' => 'backup-sources'],
        // 'my-dashboard' => ['8080/tcp' => '192.168.1.0/24'],
    ],

    'ssh' => [
        'binary' => env('SERVER_KIT_SSH', 'ssh'),
        'options' => [
            'BatchMode' => 'yes',
            'ConnectTimeout' => '10',
            // 'accept-new' trusts a server's key the first time you connect and
            // refuses if it changes later. Use 'yes' to require known_hosts.
            'StrictHostKeyChecking' => 'accept-new',
        ],
        'timeout' => 90,  // seconds for one server's whole health run
    ],

    /*
    |--------------------------------------------------------------------------
    | Standards: what a correctly set up server looks like
    |--------------------------------------------------------------------------
    | (Its operating system and services come from its type.)
    */
    'standards' => [

        'php' => [
            'version' => '8.4',          // minimum major.minor
            'extensions' => [
                'bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'intl', 'mbstring',
                'openssl', 'pdo', 'tokenizer', 'xml', 'zip',
            ],
            // The largest upload PHP accepts: one file, and one whole request (every
            // file and field in it). nginx's client_max_body_size follows post_max_size.
            'upload_max_filesize' => '64M',
            'post_max_size' => '80M',
        ],

        // Extra apt packages for Laravel servers (database drivers etc.), e.g. 'php-mysql', 'php-pgsql'.
        'php_packages' => ['php-sqlite3'],

        'composer' => true,
        'node' => null,                 // e.g. '24' (minimum major); null = don't check

        'resources' => [
            'disks' => ['/'],
            'max_disk_used_percent' => 85,
            'max_memory_used_percent' => 90,
            'max_load_per_cpu' => 2.0,
        ],

        'updates' => [
            'max_pending_security' => 0,      // more than this = fail
            'max_pending' => 20,              // more than this = warning
            'max_reboot_pending' => '7 days', // reboot waiting longer = fail
        ],
    ],

    // The server's hostname, shown in its prompt (admin@production). true = its name
    // in server-kit, a string = that name, false = leave it. Servers reached by a
    // .local name are left alone: that name comes from the hostname.
    'hostname' => true,

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    */
    'security' => [
        // The non-root user server-kit logs in as, with passwordless sudo for setup.
        // It never runs the app: that's app.user, which has no sudo, so a bad
        // dependency can't become root. `composer server user <server>` creates it.
        // Logging in as root, or as the app user, fails the admin check.
        'user' => 'admin',
        'ssh_password_login' => false,  // false = any password login fails (keys only)
        'ssh_root_login' => false,      // false = root must not log in (a key-only root login is a warning)
        'fail2ban' => true,
        'unattended_upgrades' => true,

        // Never lose your way in. The 'access' check warns when the login user
        // has fewer keys than this (one lost laptop = no SSH); 0 = don't check.
        'min_keys' => 2,
        // Private key files on this computer that `composer server access` tests,
        // besides your usual login, e.g. ['~/.ssh/backup_ed25519'].
        'backup_keys' => [],

        // A message on your phone (ntfy, see 'notify') when one of these users logs in
        // over SSH: 'always' = every login, 'first-time' = only from an address that user
        // hasn't logged in from before (IPv6: a new /64 network). server-kit logs in as
        // admin, so its own commands (setup, deploy, health, run...) send a message too:
        // expected, and a sign the alerts work. setup asks before installing them;
        // `composer server alerts` installs or updates them, `--off` takes them off.
        // A user => false = no alerts for that user; [] = none at all.
        'login_alerts' => [
            'root' => 'always',
            'admin' => 'always',
        ],
        // A message when an SSH login fails: a key that isn't allowed, a user that doesn't
        // exist or may not log in (root). SSH only takes your own addresses (firewall), so
        // this shouldn't happen. Through fail2ban (needs 'fail2ban' => true); one message
        // per address an hour. Installed with the login alerts.
        'failed_login_alerts' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications (ntfy)
    |--------------------------------------------------------------------------
    | Messages to your phone go through ntfy: install its app and subscribe to
    | the topic. Anyone who knows the topic can read them, so it lives in .env
    | and `composer server alerts` makes a long random one when there is none.
    */
    'notify' => [
        'url' => env('SERVER_KIT_NTFY_URL', 'https://ntfy.sh'),   // or your own ntfy server
        'topic' => env('SERVER_KIT_NTFY_TOPIC'),
        // 'always' alerts: logins from the same address within this many minutes of the
        // last one are one message, so a deploy (many logins) buzzes once. 0 = every login.
        'quiet_minutes' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Firewall (ufw)
    |--------------------------------------------------------------------------
    | The rules are the ports of the server's services (see 'services'). Sources
    | are names used there.
    */
    'firewall' => [
        'default_incoming' => 'deny',

        'sources' => [
            'any' => ['0.0.0.0/0', '::/0'],
            // Who may SSH in: SERVER_KIT_SSH_FROM in .env, IPs or CIDR ranges separated
            // by commas, each with an optional label (home=203.0.113.7,lan=192.168.1.0/24). SERVER_KIT_n_SSH_FROM replaces it for one server. Empty = nobody,
            // and `server:setup` offers to add the address you connect from.
            'admin' => class_exists(ServerList::class) ? ServerList::addresses(env('SERVER_KIT_SSH_FROM')) : [],
            // The servers that push backups to a vault: filled in for each vault from SERVER_KIT_n_BACKUP_TO.
            'backup-sources' => [],
            // 'office' => ['203.0.113.10'],
            // 'home'   => ['198.51.100.25'],
        ],

        // true = any allow rule on the server that no service opens fails.
        'strict' => true,

        // SSH open to the whole internet always fails the firewall check, whatever
        // the rules say. true = allow it anyway (not recommended).
        'ssh_from_anywhere' => false,

        // Warn while SSH is allowed from fewer addresses than this: one home IP that
        // changes = locked out. A range counts as enough. 0 = don't check.
        'ssh_min_sources' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Laravel application (types with 'app' => 'laravel')
    |--------------------------------------------------------------------------
    | The app folder is /var/www/ plus the name of SERVER_KIT_n_SOURCE (a repository or a folder). If it contains a 'current' symlink
    | (zero-downtime layout) that is used. Caddy serves {path}/public over HTTPS
    | for the domain in SERVER_KIT_n_URL, and gets and renews the certificate over
    | port 443. Port 80 only redirects there (http_redirect).
    */
    'app' => [
        // Owns the app folder and runs Composer, Artisan and the scheduler. No sudo
        // and no SSH login: server-kit runs its commands with `sudo -u`. Must not be
        // security.user. setup creates it (and takes sudo away from it if it had any).
        'user' => 'deploy',
        'expect_env' => 'production',
        'debug_must_be_off' => true,
        // Values the app's .env must have in production: deploy writes them into a new
        // .env and the app-env health check fails when one differs. APP_ENV, APP_DEBUG,
        // APP_KEY, APP_URL and SESSION_SECURE_COOKIE are checked without being listed.
        'env' => [
            'LOG_LEVEL' => 'warning',   // debug logs fill the disk and can hold request data
        ],
        'scheduler' => true,            // a cron entry or systemd timer runs schedule:run
        // Queue workers setup runs as the app user (systemd server-kit-queue@1..n); health
        // checks this many run. 0 = none from setup (stops any it started). 'horizon' with 1
        // worker for Horizon. Your own workers (supervisor...) need UMask 0007 too.
        'queue_workers' => 0,
        'queue_command' => 'queue:work --sleep=3 --tries=3 --max-time=3600',
        // The queues the workers take jobs from, highest priority first: 'high,default,emails'
        // or a list. Every worker serves all of them. null = the connection's default queue.
        // Per server: SERVER_KIT_n_QUEUE_WORKERS=2 and SERVER_KIT_n_QUEUES=high,default in .env.
        'queues' => null,
        'http_path' => '/up',           // must answer 200 (null = skip)
        // A visitor who types just the domain may arrive over http: Caddy opens port 80 only to
        // send them to https (nothing is served there), and tells browsers to use https from then
        // on (HSTS, one year). false = port 80 stays closed. After changing it: setup, then deploy.
        'http_redirect' => true,
        // Serve the domain only once its DNS points at SERVER_KIT_n_HOST. false = serve it
        // anyway: for a domain on a Reserved IP or load balancer in front of the server.
        'dns_check' => true,
        // What a Laravel project must pass before it is deployed, and before it is pushed (composer
        // server hooks install). They run on this computer on a clean copy of the commit; nothing is
        // added to a server. A missing package or phpstan.neon is added to your project, and you're
        // told. A project's composer.json can't switch these off; false here does.
        'phpstan' => true,              // likely bugs; level 5 at least
        'pint' => true,                 // formatting ('vendor/bin/pint' fixes it)
        'tests' => true,                // the tests, run as before_deploy says
        // How the tests run. 'auto' = 'php artisan test' when there is a phpunit.xml. Or list your own
        // commands. 'ci' = the commit must have passed CI on GitHub. null = nothing extra (the tests
        // still run while 'tests' is true). A project's own composer.json (extra.server-kit.before_deploy)
        // overrides this.
        'before_deploy' => 'auto',
        // Front-end assets (Vite), at every deploy: built on this computer in a clean checkout
        // of the commit the server has (Node is needed here, not there), then uploaded to the
        // app's 'folder'. Files of earlier builds stay 'keep_days' for pages still open in a
        // browser, then go. Skipped when package.json has no "build" script. null = never.
        'assets' => [
            'install' => null,             // null = npm ci (npm install without a package-lock.json)
            'build' => 'npm run build',
            'folder' => 'public/build',
            'keep_days' => 7,
        ],
        // Caddy's access log, for `composer server stats` (GoAccess): visitors' full addresses,
        // readable only with sudo, rolled daily and deleted after keep_days. null = no log.
        'access_log' => ['keep_days' => 14],
        'certificate_min_days' => 14,   // TLS certificate on SERVER_KIT_n_URL (null = skip); also used by the caddy check
    ],

    /*
    |--------------------------------------------------------------------------
    | Python application (types with 'app' => 'python')
    |--------------------------------------------------------------------------
    | The project folder is /srv/apps/ plus the name of SERVER_KIT_n_SOURCE; its virtualenv is '{path}/{venv}'.
    */
    'python' => [
        'version' => '3.11',            // minimum for the system python3 and the venv
        'venv' => '.venv',              // null = the project has no virtualenv
        'pip_check' => true,            // `pip check`: installed packages have compatible dependencies
        // Per project, in .env (SERVER_KIT_n_*): REPO (a git address, when you deploy from somewhere
        // other than the project's own folder), RUN_EVERY (minutes between runs, 0 = keeps running),
        // COMMAND (the file to run when the project ships no systemd folder), APT_INSTALL (apt packages to
        // install on the Pi, like python3-smbus; the project's virtualenv sees them), SITE_PACKAGES (the old
        // yes/no for that last part).
        // 'user' => null,              // the user it runs as (default: the server's alias)
        // 'memory_max' => '200M',      // most memory its programs may use together (systemd kills and restarts past it)
        // 'max_age' => '15 minutes',   // a timer's last run must be younger than this (default: twice RUN_EVERY)
    ],

    /*
    |--------------------------------------------------------------------------
    | Raspberry Pi (what setup and health do when the server is one)
    |--------------------------------------------------------------------------
    | Setup looks at the machine, not the type, and only does these on a Pi.
    | A Pi needs Debian GNU/Linux 13 (trixie), 64-bit (aarch64): the current 64-bit Raspberry Pi OS.
    | Logs stay on the SD card (so a crash or power cut leaves them to read), but capped.
    */
    'pi' => [
        'journal_max' => '100M',        // most of the SD card the logs may use
        'pi_updates' => true,           // automatic updates include Raspberry Pi's own archive (kernel, firmware)
        'interfaces' => [],             // switched on with raspi-config: 'i2c', 'spi', '1wire'
        'packages' => [],               // apt packages the hardware needs: ['python3-smbus', 'python3-rpi.gpio']
        'max_temp' => 70,               // health warns from this many °C (it slows down itself at 80)
    ],

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    | A Laravel server must have nightly backups, made by spatie/laravel-backup:
    | composer server backups installs it, schedules it and makes the first one.
    | health fails when there is none, or the newest is over 26 hours old.
    | (A Python server keeps nothing worth backing up: its checks skip backups.)
    */

    /*
    |--------------------------------------------------------------------------
    | Offsite copies, and restoring one
    |--------------------------------------------------------------------------
    | A backup on the server it protects is lost with that server, so health also
    | wants a copy somewhere else: an SFTP server or S3-compatible storage (Spaces,
    | S3, B2...). composer server backups sets it up: the login stays on the server,
    | never in your project. true = required (health fails until it is); 'host' = your
    | host's own backups are the copy (health warns, to remind you to try restoring one).
    |
    | A backup nobody has restored is a hope: composer server backups --test-restore
    | restores the newest into a throwaway place and checks it. health warns when that
    | is older than this many days (0 = never ask), and fails when the last one failed.
    | Set it for your own computer in .env: SERVER_KIT_RESTORE_TEST_DAYS=30
    */
    'offsite' => true,
    'restore_test_days' => (int) env('SERVER_KIT_RESTORE_TEST_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Backup vaults (type sftp-backup)
    |--------------------------------------------------------------------------
    | A vault takes backups from the servers whose SERVER_KIT_n_BACKUP_TO names it,
    | over SFTP with a key that can only add files. Backups are kept: the newest of each
    | of the last N days, weeks, months and years (the rest are removed, never the newest).
    | 'quota_mb' is per source (0 = no limit); a source silent for 'max_age_hours' sends
    | a phone message (ntfy, see 'notify').
    */
    'vault' => [
        'retention' => ['daily' => 7, 'weekly' => 4, 'monthly' => 12, 'yearly' => 5],
        'quota_mb' => 5000,
        'max_age_hours' => 26,
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled jobs (systemd)
    |--------------------------------------------------------------------------
    | Oneshot services started by a timer: the last run must have succeeded
    | and finished within the given age. For every server; a type's 'jobs'
    | are for its servers only.
    |   'jobs' => ['sensor-upload.service' => '15 minutes'],
    */
    'jobs' => [],

    /*
    |--------------------------------------------------------------------------
    | Health checks
    |--------------------------------------------------------------------------
    | Every check in a server's list runs. 'skip' turns checks off by name
    | ('sitemap', 'node'...), 'add' runs your own check classes too, on every
    | server.
    */
    'checks' => [
        'skip' => [],
        'add' => [],
    ],

    // The lists types choose from ('check_list' => 'laravel'). A check that
    // doesn't fit a server skips itself (Caddy without caddy, ...).
    'check_lists' => [
        'vault' => [
            Checks\OperatingSystem::class,
            Checks\PendingUpdates::class,
            Checks\RebootRequired::class,
            Checks\DiskSpace::class,
            Checks\Memory::class,
            Checks\Load::class,
            Checks\TimeSync::class,
            Checks\Firewall::class,
            Checks\SshConfig::class,
            Checks\AdminUser::class,
            Checks\Access::class,
            Checks\Fail2ban::class,
            Checks\LoginAlerts::class,
            Checks\UnattendedUpgrades::class,
            Checks\Services::class,
            Checks\VaultClients::class,
            Checks\Platform::class,
        ],
        'laravel' => [
            Checks\OperatingSystem::class,
            Checks\PendingUpdates::class,
            Checks\RebootRequired::class,
            Checks\DiskSpace::class,
            Checks\Memory::class,
            Checks\Load::class,
            Checks\TimeSync::class,
            Checks\Firewall::class,
            Checks\SshConfig::class,
            Checks\AdminUser::class,
            Checks\AppUser::class,
            Checks\Access::class,
            Checks\Fail2ban::class,
            Checks\LoginAlerts::class,
            Checks\UnattendedUpgrades::class,
            Checks\Services::class,
            Checks\Php::class,
            Checks\Composer::class,
            Checks\Node::class,
            Checks\AppEnvironment::class,
            Checks\PushHook::class,
            Checks\Deployed::class,
            Checks\Storage::class,
            Checks\Scheduler::class,
            Checks\QueueWorkers::class,
            Checks\Jobs::class,
            Checks\BackupAge::class,
            Checks\OffsiteAge::class,
            Checks\RestoreTest::class,
            Checks\Platform::class,
            Checks\Dns::class,
            Checks\Caddy::class,
            Checks\DnsToken::class,
            Checks\Certificate::class,
            Checks\HttpOk::class,
            Checks\Exposed::class,
            Checks\PublicFiles::class,
            Checks\Sitemap::class,
            Checks\NotFound::class,
        ],
        'python' => [
            Checks\OperatingSystem::class,
            Checks\PendingUpdates::class,
            Checks\RebootRequired::class,
            Checks\DiskSpace::class,
            Checks\Memory::class,
            Checks\Load::class,
            Checks\TimeSync::class,
            Checks\Firewall::class,
            Checks\SshConfig::class,
            Checks\AdminUser::class,
            Checks\Access::class,
            Checks\Fail2ban::class,
            Checks\LoginAlerts::class,
            Checks\UnattendedUpgrades::class,
            Checks\Services::class,
            Checks\RaspberryPi::class,
            Checks\Python::class,
            Checks\PythonUnits::class,
            Checks\EnvValues::class,
            Checks\Jobs::class,
        ],
    ],
];
