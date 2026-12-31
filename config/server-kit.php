<?php

use PaulBonnette\ServerKit\Health\Checks;
use PaulBonnette\ServerKit\Servers\ServerList;

/*
|--------------------------------------------------------------------------
| server-kit (beta: not yet recommended for production)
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
            'about' => 'Laravel behind nginx over HTTPS (port 443 only, certificates through DNS): high-volume websites',
            'supported' => true,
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
        // The website. Port 80 stays closed unless its URL ends :80,443 (then it only redirects to https).
        'caddy' => ['443/tcp' => 'any'],
        // HTTPS only: certbot gets certificates from Let's Encrypt through the DNS provider (SERVER_KIT_n_DNS), so port 80 stays closed.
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
                'bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'gd', 'intl', 'mbstring',
                'openssl', 'pdo', 'tokenizer', 'xml', 'zip',
            ],
            // The largest upload PHP accepts: one file, and one whole request (every
            // file and field in it). nginx's client_max_body_size follows post_max_size.
            'upload_max_filesize' => '64M',
            'post_max_size' => '80M',
            // PHP-FPM's workers (Ubuntu's own is 5, which a busy site outgrows first). Setup sizes them from the server's RAM, leaving most of it
            // for a database, Redis and the rest (a quarter for PHP; raise it on a server that only runs PHP):
            // 'memory_share' per cent of it for PHP, divided by what one busy worker takes ('worker_mb'), between 5 and 200,
            // and pm.max_requests recycles a worker after that many requests. 'max_children' => 20 fixes the number instead.
            // 'manage' => false (or 'fpm' => false) leaves the pool alone. Run setup again after resizing a server.
            'fpm' => ['manage' => true, 'memory_share' => 25, 'worker_mb' => 40, 'max_children' => null, 'max_requests' => 500],
        ],

        // Extra apt packages for Laravel servers (database drivers etc.), e.g. 'php-mysql', 'php-pgsql'.
        'php_packages' => ['php-sqlite3'],

        'node' => null,                 // e.g. '24' (minimum major); null = don't check

        'resources' => [
            'disks' => ['/'],
            'max_disk_used_percent' => 85,
            'max_memory_used_percent' => 90,
            'swap' => null,               // swap file setup makes when there is none: null = as much as the memory, 1 to 2 GB; '4G' = that much; false = none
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
    // .local name are left alone: that name comes from the hostname. With several
    // sites on one server it is the name of the first one in .env.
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

        // Other people or programs with a login of their own on the server, e.g. ['anna'].
        // The accounts check warns about every login that is not here (the admin and app user needn't be).
        'logins' => [],

        // Programs of your own that have extra rights (setuid or setgid: they run as root, or another
        // user, for everyone), e.g. ['/usr/local/bin/backup']. The root-programs check fails for any other.
        'root_programs' => [],

        // Where the server may get software from (apt), besides Ubuntu, Debian, Raspberry Pi, DigitalOcean's own
        // and the software server-kit installs, e.g. ['packages.example.com', 'ppa.launchpadcontent.net/anna/tools'].
        // The package-sources check warns about any other: whoever controls a source can become root.
        'package_sources' => [],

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
        // this shouldn't happen. Through fail2ban; one message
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
    | port 443. Port 80 is closed, or only redirects there when the URL ends :80,443.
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
        // After a deploy the site answers with a server error (HTTP 5xx): put the code back at the deploy before it, as
        // `composer server rollback` does. Not when that deploy ran migrations (they aren't undone): it says so instead.
        'rollback_on_failure' => true,
        // SERVER_KIT_n_BASIC_AUTH=user:password puts a password in front of the whole site (a staging copy): the web server asks
        // before the app sees anything, and only a hash is on the server. Paths here stay open without it: exact ('/up') or
        // a folder ('/webhooks/*'), for a payment webhook or the app's own health route that other services call.
        'basic_auth_open' => [],
        // Queue workers setup runs as the app user (systemd server-kit-queue-<alias>@1..n); health
        // checks this many run. 0 = none from setup (stops any it started). 'horizon' with 1
        // worker for Horizon. Your own workers (supervisor...) need UMask 0007 too.
        'queue_workers' => 0,
        'queue_command' => 'queue:work --sleep=3 --tries=3 --max-time=3600',
        // The queues the workers take jobs from, highest priority first: 'high,default,emails'
        // or a list. Every worker serves all of them. null = the connection's default queue.
        // Per server: SERVER_KIT_n_QUEUE_WORKERS=2 and SERVER_KIT_n_QUEUES=high,default in .env.
        'queues' => null,
        // health warns (queue-wait) when a job (in the database, Valkey or Redis) has waited longer than this.
        'queue_max_wait' => '10 minutes',
        // Valkey (works like Redis) for queues, cache and sessions, instead of the app's database: 'composer server redis' asks and
        // sets it up. Per server: SERVER_KIT_n_REDIS=valkey (or none) and SERVER_KIT_n_REDIS_FOR=queue,cache,sessions.
        'redis' => null,
        'redis_for' => 'queue,cache',
        'redis_memory_share' => 10,     // per cent of the server's RAM it may use (at least 64 MB)
        'redis_max_memory' => null,     // a fixed number of MB instead
        'http_path' => '/up',           // the page that must answer 200
        // 'composer server sitemap NAME' has spatie/laravel-sitemap make the sitemap every night. A sitemap older than
        // this many days fails the check sitemap-job: the job doesn't run.
        'sitemap_days' => 7,
        // Port 80 is closed unless the URL says so: SERVER_KIT_n_URL=example.com:80,443 serves the site on 443 and
        // opens port 80 only to send visitors who type the domain to https (nothing is served there), and tells
        // browsers to use https from then on (HSTS, one year). The URL sets this; after changing it: setup, then deploy.
        'http_redirect' => false,
        // Serve the domain only once its DNS points at SERVER_KIT_n_HOST. false = serve it
        // anyway: for a domain on a Reserved IP or load balancer in front of the server. Only setup and
        // deploy use this: health still checks the domain (say why it's all right: composer server excuse).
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
        'certificate_min_days' => 14,   // TLS certificate on SERVER_KIT_n_URL fewer than this many days left = fail; also used by the caddy check
    ],

    /*
    |--------------------------------------------------------------------------
    | Software recipes
    |--------------------------------------------------------------------------
    | Vendor software that isn't in Ubuntu, or that you want newer. A server picks recipes by name in .env:
    |     SERVER_KIT_1_SOFTWARE=ibm-i-odbc,ffmpeg          (or: composer server edit shop --software=ibm-i-odbc,ffmpeg)
    | `setup` installs them (run it again to upgrade a repository's packages), and `health` checks each one:
    | packages installed, pinned file unchanged, files and commands working, services running, nothing newer.
    | Taking a name out of the list doesn't uninstall it.
    |
    | A recipe has ONE source:
    |   'packages' only   Ubuntu's own repository
    |   'apt_repo'        a vendor's signed repository: ['key' => https address, 'line' => 'deb [arch=...] https://... suite component']
    |                     ({codename}, {release} and {arch} become noble, 24.04, amd64). The key is kept for that repository
    |                     alone. A line with trusted=yes is refused: use 'deb' for a vendor with no signature.
    |                     Optional 'fingerprint' pins the key itself. A list of repositories works too.
    |   'deb'             ['url' => ..., 'sha256' => ...]: one file, installed only if it is the file that was tested
    |   'zip'             ['url' => ..., 'sha256' => ..., 'to' => '/opt/...']
    | A pinned file doesn't update by itself: change the url and sha256 together when you have tested the new one.
    | Also: 'packages' (Ubuntu packages, installed first), 'arch' and 'os' (where it works: setup refuses elsewhere),
    | 'php' (PHP extensions to install and check), 'services' (enabled and checked), 'env' (variables for apt, such as
    | ACCEPT_EULA), 'touch' (files made before installing), 'after' (commands run as root after a pinned file is
    | installed), 'auto_update' (let the automatic security updates take this repository too), 'odbc_driver'
    | (registered in odbcinst.ini when the package didn't), 'ldconfig' (libraries folder).
    |
    | 'checks': 'files' (must exist; * and ? allowed), 'run' (command => text its output must contain),
    | 'tcp' (setting => port: the server must reach it; the address is that setting in .env, for example
    | SERVER_KIT_1_IBMI_HOST). Your own recipes go here too; `composer server config` copies this section.
    | Every address and checksum below was checked in December 2026 (see TESTING.md); vendors move things, so check
    | the vendor's own instructions again before relying on one.
    */
    'software' => [

        // ---- Databases and their drivers
        'ibm-i-odbc' => [   // IBM i / Db2 for i from PHP (pdo_odbc) or Python (pyodbc). IBM's repository is unsigned: the file is pinned.
            'arch' => ['amd64'],
            'packages' => ['unixodbc'],
            'deb' => [
                'package' => 'ibm-iaccess',
                'url' => 'https://public.dhe.ibm.com/software/ibmi/products/odbc/debs/dists/1.1.0/main/binary-amd64/ibm-iaccess-1.1.0.29-1.0.amd64.deb',
                'sha256' => 'e60e968d2cee96b2851964456f5b31ab990b1aa47d8f2399607809f7d4514f58',
            ],
            'odbc_driver' => ['name' => 'IBM i Access ODBC Driver', 'library' => '/opt/ibm/iaccess/lib64/libcwbodbc.so'],
            'php' => ['pdo_odbc'],
            'checks' => [
                'files' => ['/opt/ibm/iaccess/lib64/libcwbodbc.so'],
                'run' => ['odbcinst -q -d' => 'IBM i Access ODBC Driver'],
                'tcp' => ['ibmi_host' => 8471],   // optional: SERVER_KIT_n_IBMI_HOST is where your IBM i is
            ],
        ],
        'microsoft-odbc' => [   // SQL Server from PHP (pdo_odbc) or Python (pyodbc). Naming it accepts Microsoft's licence terms.
            'os' => ['ubuntu'],
            'arch' => ['amd64', 'arm64'],
            'apt_repo' => [
                'key' => 'https://packages.microsoft.com/keys/microsoft.asc',
                'line' => 'deb [arch=amd64,arm64] https://packages.microsoft.com/ubuntu/{release}/prod {codename} main',
            ],
            'packages' => ['unixodbc', 'msodbcsql18'],
            'env' => ['ACCEPT_EULA' => 'Y'],
            'php' => ['pdo_odbc'],
            'checks' => ['run' => ['odbcinst -q -d' => 'ODBC Driver 18 for SQL Server']],
        ],
        'oracle-instantclient' => [   // Oracle from PHP (oci8) or Python. Oracle's licence applies. The file is pinned: Oracle replaces it at the same address, so a new one is refused until you check it and change the sha256.
            'arch' => ['amd64'],
            'packages' => ['libaio1t64', 'unzip'],
            'zip' => [
                'url' => 'https://download.oracle.com/otn_software/linux/instantclient/instantclient-basiclite-linuxx64.zip',
                'sha256' => 'c36bd3c341cf194fed0a1b71cbd66bfcd37a9d12e1bcfb2c841def272bc9446a',
                'to' => '/opt/oracle',
            ],
            'ldconfig' => '/opt/oracle/instantclient_*',
            'checks' => ['files' => ['/opt/oracle/instantclient_*/libclntsh.so']],
        ],
        'postgresql-client' => [   // a newer psql, pg_dump and friends than Ubuntu ships (for the server itself, list postgresql-17)
            'apt_repo' => [
                'key' => 'https://www.postgresql.org/media/keys/ACCC4CF8.asc',
                'line' => 'deb https://apt.postgresql.org/pub/repos/apt {codename}-pgdg main',
            ],
            'packages' => ['postgresql-client-17'],
            'auto_update' => true,
            'checks' => ['run' => ['psql --version' => 'psql (PostgreSQL) 17']],
        ],
        'mysql-client' => [   // a current MySQL 8.4 LTS client
            'os' => ['ubuntu'],
            'apt_repo' => [
                'key' => 'https://repo.mysql.com/RPM-GPG-KEY-mysql-2023',
                'line' => 'deb https://repo.mysql.com/apt/ubuntu {codename} mysql-8.4-lts mysql-tools',
            ],
            'packages' => ['mysql-client'],
            'auto_update' => true,
            'checks' => ['run' => ['mysql --version' => 'Ver 8.4']],
        ],
        'mongodb' => [   // MongoDB 8.0 server. Add your own users and bindings: it listens on localhost only until you change that.
            'os' => ['ubuntu'],
            'arch' => ['amd64', 'arm64'],
            'apt_repo' => [
                'key' => 'https://www.mongodb.org/static/pgp/server-8.0.asc',
                'line' => 'deb [arch=amd64,arm64] https://repo.mongodb.org/apt/ubuntu {codename}/mongodb-org/8.0 multiverse',
            ],
            'packages' => ['mongodb-org'],
            'services' => ['mongod'],
            'checks' => ['run' => ['mongod --version' => 'db version v8.0']],
        ],
        'redis' => [   // a current Redis, newer than Ubuntu's
            'apt_repo' => [
                'key' => 'https://packages.redis.io/gpg',
                'line' => 'deb https://packages.redis.io/deb {codename} main',
            ],
            'packages' => ['redis'],
            'services' => ['redis-server'],
            'checks' => ['run' => ['redis-server --version' => 'Redis server']],
        ],
        'influxdb' => [   // time-series storage, for example a Pi's sensor readings
            'apt_repo' => [
                'key' => 'https://repos.influxdata.com/influxdata-archive.key',
                'line' => 'deb https://repos.influxdata.com/debian stable main',
            ],
            'packages' => ['influxdb2'],
            'services' => ['influxdb'],
            'checks' => ['run' => ['influxd version' => 'InfluxDB']],
        ],
        'elasticsearch' => [   // search for Laravel Scout. Elastic's licence applies. It makes its own password on install: read it, then configure it before relying on it.
            'arch' => ['amd64', 'arm64'],
            'apt_repo' => [
                'key' => 'https://artifacts.elastic.co/GPG-KEY-elasticsearch',
                'line' => 'deb https://artifacts.elastic.co/packages/8.x/apt stable main',
            ],
            'packages' => ['elasticsearch'],
            'checks' => ['files' => ['/usr/share/elasticsearch/bin/elasticsearch']],
        ],
        'meilisearch' => [   // search for Laravel Scout. Its apt repository is unsigned, so the release .deb is pinned. It needs its own configuration before it runs.
            'arch' => ['amd64'],
            'deb' => [
                'package' => 'meilisearch',
                'url' => 'https://github.com/meilisearch/meilisearch/releases/download/v1.60.2/meilisearch.deb',
                'sha256' => '1c6e565cfad712853667ca466d6bde086047a1c958105b9e7701c3d1b3e886b6',
            ],
            'checks' => ['run' => ['meilisearch --version' => 'meilisearch']],
        ],
        'rabbitmq' => [   // message queues: Erlang and the server, both from RabbitMQ's own repositories
            'os' => ['ubuntu'],
            'apt_repo' => [
                [
                    'key' => 'https://github.com/rabbitmq/signing-keys/releases/download/3.0/cloudsmith.rabbitmq-erlang.E495BB49CC4BBE5B.key',
                    'line' => 'deb https://deb1.rabbitmq.com/rabbitmq-erlang/ubuntu/{codename} {codename} main',
                ],
                [
                    'key' => 'https://github.com/rabbitmq/signing-keys/releases/download/3.0/cloudsmith.rabbitmq-server.9F4587F226208342.key',
                    'line' => 'deb https://deb1.rabbitmq.com/rabbitmq-server/ubuntu/{codename} {codename} main',
                ],
            ],
            'packages' => [
                'erlang-base', 'erlang-asn1', 'erlang-crypto', 'erlang-eldap', 'erlang-ftp', 'erlang-inets', 'erlang-mnesia',
                'erlang-os-mon', 'erlang-parsetools', 'erlang-public-key', 'erlang-runtime-tools', 'erlang-snmp', 'erlang-ssl',
                'erlang-syntax-tools', 'erlang-tftp', 'erlang-tools', 'erlang-xmerl', 'rabbitmq-server',
            ],
            'services' => ['rabbitmq-server'],
            'checks' => ['run' => ['rabbitmqctl version' => '.']],
        ],

        // ---- Documents, images and media (Ubuntu's own packages)
        'ffmpeg' => [
            'packages' => ['ffmpeg'],
            'checks' => ['run' => ['ffmpeg -version' => 'ffmpeg version']],
        ],
        'imagemagick' => [   // image and PDF processing (PHP imagick). Ubuntu's ImageMagick blocks PDFs in /etc/ImageMagick-6/policy.xml until you allow them.
            'packages' => ['imagemagick', 'ghostscript'],
            'php' => ['imagick'],
            'checks' => ['run' => ['convert -version' => 'ImageMagick', 'gs --version' => '.']],
        ],
        'libreoffice' => [   // Word and Excel to PDF, headless
            'packages' => ['libreoffice-writer', 'libreoffice-calc'],
            'checks' => ['run' => ['soffice --headless --version' => 'LibreOffice']],
        ],
        'tesseract' => [   // reading text from scans and PDFs
            'packages' => ['tesseract-ocr', 'poppler-utils'],
            'checks' => ['run' => ['tesseract --version' => 'tesseract', 'pdftotext -v' => 'pdftotext']],
        ],
        'google-chrome' => [   // PDFs and screenshots (Browsershot, Puppeteer). Google's terms apply.
            'arch' => ['amd64'],
            'touch' => ['/etc/default/google-chrome'],   // keeps Chrome from adding its own copy of this repository
            'apt_repo' => [
                'key' => 'https://dl.google.com/linux/linux_signing_key.pub',
                'line' => 'deb [arch=amd64] https://dl.google.com/linux/chrome/deb/ stable main',
            ],
            'packages' => ['google-chrome-stable'],
            'auto_update' => true,
            'checks' => ['run' => ['google-chrome --version' => 'Google Chrome']],
        ],
        'wkhtmltopdf' => [   // PDFs from HTML (Snappy). The project is no longer developed: keep it away from untrusted HTML.
            'arch' => ['amd64'],
            'deb' => [
                'package' => 'wkhtmltox',
                'url' => 'https://github.com/wkhtmltopdf/packaging/releases/download/0.12.6.1-3/wkhtmltox_0.12.6.1-3.jammy_amd64.deb',
                'sha256' => '4f723b2691ad8638a9df960e0421d346d7315083e3583a334f33362280ddba15',
            ],
            'checks' => ['run' => ['wkhtmltopdf --version' => 'wkhtmltopdf 0.12.6']],
        ],
        'clamav' => [   // virus-scanning uploads (it downloads its signatures after install)
            'packages' => ['clamav', 'clamav-freshclam'],
            'services' => ['clamav-freshclam'],
            'checks' => ['run' => ['clamscan --version' => 'ClamAV']],
        ],

        // ---- Reaching and running things
        'docker' => [   // Docker Engine. Careful: a published container port bypasses the ufw firewall rules.
            'os' => ['ubuntu'],
            'arch' => ['amd64', 'arm64'],
            'apt_repo' => [
                'key' => 'https://download.docker.com/linux/ubuntu/gpg',
                'line' => 'deb [arch={arch}] https://download.docker.com/linux/ubuntu {codename} stable',
            ],
            'packages' => ['docker-ce', 'docker-ce-cli', 'containerd.io', 'docker-buildx-plugin', 'docker-compose-plugin'],
            'services' => ['docker'],
            'checks' => ['run' => ['docker --version' => 'Docker version']],
        ],
        'tailscale' => [   // private access to a server behind a firewall. Then, once: sudo tailscale up
            'os' => ['ubuntu'],
            'apt_repo' => [
                'key' => 'https://pkgs.tailscale.com/stable/ubuntu/{codename}.noarmor.gpg',
                'line' => 'deb https://pkgs.tailscale.com/stable/ubuntu {codename} main',
            ],
            'packages' => ['tailscale'],
            'services' => ['tailscaled'],
            'auto_update' => true,
            'checks' => ['run' => ['tailscale version' => '.']],
        ],
        'cloudflared' => [   // Cloudflare Tunnel: a site from behind a firewall with no open port. Then: cloudflared service install TOKEN
            'apt_repo' => [
                'key' => 'https://pkg.cloudflare.com/cloudflare-main.gpg',
                'line' => 'deb https://pkg.cloudflare.com/cloudflared any main',
            ],
            'packages' => ['cloudflared'],
            'auto_update' => true,
            'checks' => ['run' => ['cloudflared --version' => 'cloudflared version']],
        ],
        'nginx-mainline' => [   // a newer nginx than Ubuntu's, for a laravel-nginx server. Not beside Caddy: both want port 443.
            'os' => ['ubuntu'],
            'apt_repo' => [
                'key' => 'https://nginx.org/keys/nginx_signing.key',
                'line' => 'deb https://nginx.org/packages/mainline/ubuntu {codename} nginx',
            ],
            'packages' => ['nginx'],
            'auto_update' => true,
            'checks' => ['run' => ['nginx -v' => 'nginx/']],
        ],
        'python-deadsnakes' => [   // a Python newer or older than Ubuntu's, from the deadsnakes archive
            'os' => ['ubuntu'],
            'apt_repo' => [
                'key' => 'https://keyserver.ubuntu.com/pks/lookup?op=get&search=0xF23C5A6CF475977595C89F51BA6932366A755776',
                'line' => 'deb https://ppa.launchpadcontent.net/deadsnakes/ppa/ubuntu {codename} main',
            ],
            'packages' => ['python3.13', 'python3.13-venv'],
            'checks' => ['run' => ['python3.13 --version' => 'Python 3.13']],
        ],
        'mosquitto' => [   // MQTT: messages between sensors and servers
            'packages' => ['mosquitto', 'mosquitto-clients'],
            'services' => ['mosquitto'],
            'checks' => ['run' => ['mosquitto -h' => 'mosquitto version']],
        ],

        // ---- Monitoring
        'node-exporter' => [   // server metrics for Prometheus. Port 9100 stays closed unless you open it.
            'packages' => ['prometheus-node-exporter'],
            'services' => ['prometheus-node-exporter'],
            'checks' => ['run' => ['curl -s http://127.0.0.1:9100/metrics' => 'node_cpu_seconds_total']],
        ],
        'grafana' => [   // dashboards
            'apt_repo' => [
                'key' => 'https://apt.grafana.com/gpg.key',
                'line' => 'deb https://apt.grafana.com stable main',
            ],
            'packages' => ['grafana'],
            'services' => ['grafana-server'],
            'checks' => ['files' => ['/usr/sbin/grafana-server']],
        ],
        'datadog-agent' => [   // hosted monitoring. It runs only after you give it your key in /etc/datadog-agent/datadog.yaml.
            'arch' => ['amd64', 'arm64'],
            'apt_repo' => [
                'key' => 'https://keys.datadoghq.com/DATADOG_APT_KEY_CURRENT.public',
                'line' => 'deb https://apt.datadoghq.com/ stable 7',
            ],
            'packages' => ['datadog-agent'],
            'checks' => ['files' => ['/opt/datadog-agent/bin/agent/agent']],
        ],

        // ---- Tools for scripts and backups
        'aws-cli' => [   // S3 and other AWS tools. The zip is replaced at the same address on every release: a newer one is refused until you check it and change the sha256.
            'arch' => ['amd64'],
            'packages' => ['unzip'],
            'zip' => [
                'url' => 'https://awscli.amazonaws.com/awscli-exe-linux-x86_64.zip',
                'sha256' => '814ff4b326b77832924082ce5b23a562795d56972db977a6fe0a64ff683c7129',
                'to' => '/opt/awscli',
            ],
            'after' => ['/opt/awscli/aws/install --update'],
            'checks' => ['run' => ['aws --version' => 'aws-cli/2']],
        ],
        'rclone' => [   // syncing files to cloud storage
            'arch' => ['amd64'],
            'deb' => [
                'package' => 'rclone',
                'url' => 'https://downloads.rclone.org/v1.76.1/rclone-v1.76.1-linux-amd64.deb',
                'sha256' => '4518e2fe43af85d241153f03e85e0fc16f52d89c07425fc500cfa23b8b59d108',
            ],
            'checks' => ['run' => ['rclone version' => 'rclone v1.76']],
        ],
        'litestream' => [   // continuous backup of SQLite databases to cloud storage. Configure /etc/litestream.yml, then enable its service.
            'arch' => ['amd64'],
            'deb' => [
                'package' => 'litestream',
                'url' => 'https://github.com/benbjohnson/litestream/releases/download/v0.5.21/litestream-0.5.21-linux-x86_64.deb',
                'sha256' => 'af7f16bf7d5783e464c4d52375c46081ad0b91dd69430f2defeae30fb96c26fd',
            ],
            'checks' => ['run' => ['litestream version' => 'v0.5']],
        ],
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
    | is older than this many days (at least 1), and fails when the last one failed.
    | Set it for your own computer in .env: SERVER_KIT_RESTORE_TEST_DAYS=30
    */
    'offsite' => true,
    'restore_test_days' => (int) env('SERVER_KIT_RESTORE_TEST_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Test of the contact in security.txt
    |--------------------------------------------------------------------------
    | A contact form that opens can still lose every message. Send yourself one:
    | composer server security-txt --test asks whether it arrived. health warns when
    | that is older than this many days (at least 1), and fails when it didn't arrive.
    | Set it for your own computer in .env: SERVER_KIT_CONTACT_TEST_DAYS=30
    */
    'contact_test_days' => (int) env('SERVER_KIT_CONTACT_TEST_DAYS', 30),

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
    | Every check in a server's list runs. 'add' runs your own check classes
    | too, on every server; each needs a name() of its own. When a check may
    | fail on a server, say why: composer server excuse.
    */
    'checks' => [
        'add' => [],
    ],

    // The lists types choose from ('check_list' => 'laravel'). A check that
    // doesn't fit a server skips itself (Caddy without caddy, ...).
    'check_lists' => [
        'vault' => [
            Checks\OperatingSystem::class,
            Checks\PendingUpdates::class,
            Checks\PackageSources::class,
            Checks\RebootRequired::class,
            Checks\DiskSpace::class,
            Checks\Memory::class,
            Checks\Swap::class,
            Checks\Load::class,
            Checks\TimeSync::class,
            Checks\Firewall::class,
            Checks\Listening::class,
            Checks\SshConfig::class,
            Checks\HardeningCheck::class,
            Checks\AdminUser::class,
            Checks\Accounts::class,
            Checks\AppArmor::class,
            Checks\RootPrograms::class,
            Checks\Permissions::class,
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
            Checks\PackageSources::class,
            Checks\RebootRequired::class,
            Checks\DiskSpace::class,
            Checks\Memory::class,
            Checks\Swap::class,
            Checks\Load::class,
            Checks\TimeSync::class,
            Checks\Firewall::class,
            Checks\Listening::class,
            Checks\SshConfig::class,
            Checks\HardeningCheck::class,
            Checks\AdminUser::class,
            Checks\Accounts::class,
            Checks\AppArmor::class,
            Checks\RootPrograms::class,
            Checks\Permissions::class,
            Checks\AppUser::class,
            Checks\Access::class,
            Checks\Fail2ban::class,
            Checks\LoginAlerts::class,
            Checks\UnattendedUpgrades::class,
            Checks\Services::class,
            Checks\Php::class,
            Checks\PhpFpm::class,
            Checks\Composer::class,
            Checks\Preflight::class,
            Checks\Node::class,
            Checks\Software::class,
            Checks\AptPackages::class,
            Checks\AppEnvironment::class,
            Checks\PushHook::class,
            Checks\Deployed::class,
            Checks\Storage::class,
            Checks\Scheduler::class,
            Checks\QueueWorkers::class,
            Checks\QueueWait::class,
            Checks\RedisServer::class,
            Checks\Jobs::class,
            Checks\BackupAge::class,
            Checks\OffsiteAge::class,
            Checks\RestoreTest::class,
            Checks\Platform::class,
            Checks\Dns::class,
            Checks\Caddy::class,
            Checks\Nginx::class,
            Checks\DnsToken::class,
            Checks\Certificate::class,
            Checks\HttpOk::class,
            Checks\BasicAuthCheck::class,
            Checks\SitemapJob::class,
            Checks\Sitemap::class,
            Checks\BrokenLinks::class,
            Checks\SecurityTxtFile::class,
            Checks\ContactTested::class,
            Checks\LeakedSecrets::class,
        ],
        'python' => [
            Checks\OperatingSystem::class,
            Checks\PendingUpdates::class,
            Checks\PackageSources::class,
            Checks\RebootRequired::class,
            Checks\DiskSpace::class,
            Checks\Memory::class,
            Checks\Swap::class,
            Checks\Load::class,
            Checks\TimeSync::class,
            Checks\Firewall::class,
            Checks\Listening::class,
            Checks\SshConfig::class,
            Checks\HardeningCheck::class,
            Checks\AdminUser::class,
            Checks\Accounts::class,
            Checks\AppArmor::class,
            Checks\RootPrograms::class,
            Checks\Permissions::class,
            Checks\Access::class,
            Checks\Fail2ban::class,
            Checks\LoginAlerts::class,
            Checks\UnattendedUpgrades::class,
            Checks\Services::class,
            Checks\RaspberryPi::class,
            Checks\Python::class,
            Checks\Software::class,
            Checks\AptPackages::class,
            Checks\PythonUnits::class,
            Checks\EnvValues::class,
            Checks\Jobs::class,
            Checks\LeakedSecrets::class,
        ],
    ],
];
