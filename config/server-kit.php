<?php

use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Servers\ServerList;

/*
|--------------------------------------------------------------------------
| server-kit (WORK IN PROGRESS: do not use on servers you care about yet)
|--------------------------------------------------------------------------
|
| How settings are resolved for one server:
|   1. everything in this file,
|   2. then 'role_overrides' for the server's role (e.g. 'python'),
|   3. then 'overrides' for the server's name.
| Override keys use dot notation ('firewall.strict' => false). Two special
| keys edit the rule list instead of replacing it:
|   'firewall.rules.add'    => [ [rule], [rule] ]
|   'firewall.rules.remove' => [ 3306, '6001:6002' ]   (by port)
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
    |   SERVER_KIT_1_PATH=/var/www/app     SERVER_KIT_1_URL=https://example.com
    |   SERVER_KIT_1_ROLE=laravel|python   SERVER_KIT_1_TAGS=web,production
    |   SERVER_KIT_1_IDENTITY=~/.ssh/id_ed25519   (optional key file)
    |   SERVER_KIT_1_DB_PASSWORD=...       (optional; otherwise random, made on the server)
    | The alias is lowercase letters and digits, starting with a letter: the app's
    | database is named after it, and its user is {alias}_user.
    | You can also list servers here directly, keyed by name, with the same
    | keys in lower case: 'web-2' => ['host' => '...', 'role' => 'laravel'].
    */
    'servers' => ServerList::fromEnv(),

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
    */
    'standards' => [

        // Any of these is accepted. 'id' and 'version' come from /etc/os-release.
        'os' => [
            ['id' => 'ubuntu', 'version' => '26.04'],
        ],

        'php' => [
            'version' => '8.4',          // minimum major.minor
            'extensions' => [
                'bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'intl', 'mbstring',
                'openssl', 'pdo', 'tokenizer', 'xml', 'zip',
            ],
        ],

        // Extra apt packages for the laravel role (database drivers etc.), e.g. 'php-mysql', 'php-pgsql'.
        'php_packages' => ['php-sqlite3'],

        'composer' => true,
        'node' => null,                 // e.g. '24' (minimum major); null = don't check

        // systemd units that must be active. * matches any version ('php*-fpm').
        'services' => ['caddy', 'php*-fpm', 'cron'],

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
        // Logging in as root, or as the app user, fails the admin-user check.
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
    ],

    /*
    |--------------------------------------------------------------------------
    | Firewall (ufw)
    |--------------------------------------------------------------------------
    | Each rule names a port (or 'from:to' range), a protocol, and exactly who
    | may connect. Sources are names from 'sources' or raw IPs / CIDR ranges.
    */
    'firewall' => [
        'default_incoming' => 'deny',

        'sources' => [
            'any' => ['0.0.0.0/0', '::/0'],
            // Who may SSH in: SERVER_KIT_SSH_FROM in .env, IPs or CIDR ranges separated
            // by commas. SERVER_KIT_n_SSH_FROM replaces it for one server. Empty = nobody,
            // and `server:setup` offers to add the address you connect from.
            'admin' => ServerList::addresses(env('SERVER_KIT_SSH_FROM')),
            // 'office' => ['203.0.113.10'],
            // 'home'   => ['198.51.100.25'],
            // 'lan'    => ['192.168.1.0/24'],
        ],

        'rules' => [
            ['port' => 22, 'proto' => 'tcp', 'from' => ['admin'], 'comment' => 'SSH'],
            ['port' => 443, 'proto' => 'tcp', 'from' => ['any'], 'comment' => 'HTTPS'],
        ],

        // true = any allow rule on the server that isn't listed above fails.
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
    | Laravel application (role 'laravel')
    |--------------------------------------------------------------------------
    | SERVER_KIT_n_PATH is the app folder. If it contains a 'current' symlink
    | (zero-downtime layout) that is used. Caddy serves {path}/public over HTTPS
    | for the domain in SERVER_KIT_n_URL, and gets and renews the certificate over
    | port 443, so port 80 stays closed.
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
        'queue_workers' => 0,           // minimum running queue:work / horizon processes
        'http_path' => '/up',           // must answer 200 (null = skip)
        // Serve the domain only once its DNS points at SERVER_KIT_n_HOST. false = serve it
        // anyway: for a domain on a Reserved IP or load balancer in front of the server.
        'dns_check' => true,
        'certificate_min_days' => 14,   // TLS certificate on SERVER_KIT_n_URL (null = skip); also used by the caddy check
    ],

    /*
    |--------------------------------------------------------------------------
    | coturn: a TURN relay (WebRTC), for servers with 'coturn' in standards.services
    |--------------------------------------------------------------------------
    | setup installs it, writes /etc/turnserver.conf and opens the port (UDP and
    | TCP) and relay range (UDP) in the firewall. Passwords are short-lived and
    | signed by the app with a shared secret (TURN REST API): setup makes the
    | secret on the server the first time and keeps it; the app's TURN_SECRET
    | must match it. Relaying to private and internal addresses is refused.
    */
    'coturn' => [
        'port' => 3478,
        'relay_ports' => '49160:49260',  // UDP range for relayed media: about 2 ports per call
        'realm' => null,                 // null = the site's domain, or the server's name
        'total_quota' => 2000,           // most relayed sessions at once
        'max_allocate_lifetime' => 120,  // seconds a relay lasts without a refresh
        'stale_nonce' => 600,            // seconds before a client must authenticate again
    ],

    /*
    |--------------------------------------------------------------------------
    | Python application (role 'python')
    |--------------------------------------------------------------------------
    | SERVER_KIT_n_PATH is the project folder; its virtualenv is '{path}/{venv}'.
    */
    'python' => [
        'version' => '3.11',            // minimum for the system python3 and the venv
        'venv' => '.venv',              // null = the project has no virtualenv
        'pip_check' => true,            // `pip check`: installed packages have compatible dependencies
    ],

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    | Newest file under 'path' must be younger than 'max_age'. false = no check.
    */
    'backups' => false,
    // 'backups' => ['path' => '/var/backups/myapp', 'max_age' => '26 hours'],

    /*
    |--------------------------------------------------------------------------
    | Scheduled jobs (systemd)
    |--------------------------------------------------------------------------
    | Oneshot services started by a timer: the last run must have succeeded
    | and finished within the given age.
    |   'jobs' => ['sensor-upload.service' => '15 minutes'],
    */
    'jobs' => [],

    /*
    |--------------------------------------------------------------------------
    | Checks to run for each role
    |--------------------------------------------------------------------------
    */
    'roles' => [
        'laravel' => [
            Checks\OperatingSystem::class,
            Checks\PendingUpdates::class,
            Checks\RebootRequired::class,
            Checks\DiskSpace::class,
            Checks\Memory::class,
            Checks\Load::class,
            Checks\TimeSync::class,
            Checks\Firewall::class,
            Checks\AdminUser::class,
            Checks\AppUser::class,
            Checks\Access::class,
            Checks\SshConfig::class,
            Checks\Fail2ban::class,
            Checks\UnattendedUpgrades::class,
            Checks\Services::class,
            Checks\Php::class,
            Checks\Composer::class,
            Checks\Node::class,
            Checks\AppEnvironment::class,
            Checks\Scheduler::class,
            Checks\QueueWorkers::class,
            Checks\Jobs::class,
            Checks\BackupAge::class,
            Checks\Dns::class,
            Checks\Caddy::class,
            Checks\Coturn::class,
            Checks\HttpOk::class,
            Checks\Certificate::class,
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
            Checks\AdminUser::class,
            Checks\Access::class,
            Checks\SshConfig::class,
            Checks\Fail2ban::class,
            Checks\UnattendedUpgrades::class,
            Checks\Services::class,
            Checks\Python::class,
            Checks\Coturn::class,
            Checks\Jobs::class,
            Checks\BackupAge::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Role overrides
    |--------------------------------------------------------------------------
    */
    'role_overrides' => [
        // Python projects run on Ubuntu servers or on Raspberry Pis.
        'python' => [
            'standards.os' => [
                ['id' => 'ubuntu', 'version' => '26.04'],
                ['id' => 'debian', 'version' => '12'],     // Raspberry Pi OS 64-bit (Bookworm)
                ['id' => 'debian', 'version' => '13'],     // Raspberry Pi OS 64-bit (Trixie)
                ['id' => 'raspbian', 'version' => '12'],   // Raspberry Pi OS 32-bit
            ],
            'standards.services' => ['ssh', 'cron'],
            'firewall.rules' => [
                ['port' => 22, 'proto' => 'tcp', 'from' => ['admin'], 'comment' => 'SSH'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Per-server overrides (keyed by server name)
    |--------------------------------------------------------------------------
    */
    'overrides' => [
        // 'staging' => [
        //     'app.expect_env' => 'staging',
        //     'app.debug_must_be_off' => false,
        //     'firewall.rules.add' => [['port' => 8080, 'proto' => 'tcp', 'from' => ['office']]],
        //     'firewall.rules.remove' => [80],
        // ],
    ],
];
