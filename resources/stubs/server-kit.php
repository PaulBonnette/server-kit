<?php

/*
|--------------------------------------------------------------------------
| server-kit: this project's settings (WORK IN PROGRESS)
|--------------------------------------------------------------------------
| server-kit, because AI: bots try every server for every mistake, so check
| every server before they do.
|
| The standards live in the package: server types, services and their ports,
| PHP extensions, security settings and health checks. `composer update`
| brings new checks and fixes; nothing here needs to change for that.
|
| Put here only what this project does differently. Each line below shows the
| standard value: uncomment it and change it.
|   Every setting, with what it does:    composer server config --all
|   What this file changes:              composer server config --compare
|
| The servers themselves are in .env, never in git (composer server add):
|   SERVER_KIT_1_ALIAS=production   SERVER_KIT_1_HOST=203.0.113.9
|   SERVER_KIT_1_TYPE=laravel-caddy SERVER_KIT_1_URL=https://example.com
*/

return [

    /*
    | The standard types (as of this server-kit; the live list: composer server
    | config --all). A server's type is SERVER_KIT_n_TYPE in .env.
    |
    |   laravel-caddy   supported          Laravel behind Caddy over HTTPS: medium to heavy load websites
    |   laravel-nginx   supported          Laravel behind nginx over HTTPS (port 443 only, certificates through DNS): high-volume websites
    |   pi-python       supported          Python on a Raspberry Pi: sensors that push data out, no port open but SSH
    |   pi-python-http  supported          Python on a Raspberry Pi with a browser page on port 80 (for your SSH_FROM addresses)
    |   sftp-backup     supported          A backup vault: other servers push backups to it over SFTP; it keeps them and rotates them, and nothing can delete them from outside
    |
    |   service   opens
    |   ssh       22/tcp from 'admin' (SERVER_KIT_SSH_FROM in .env)
    |   caddy     443/tcp from anyone, and 80/tcp only to redirect there (app.http_redirect)
    |   nginx     443/tcp from anyone
    |   http      80/tcp from 'admin' (the same addresses as SSH)
    |   vault     2222/tcp from the servers that push backups to it (their SERVER_KIT_n_BACKUP_TO)
    |
    | The app's database: add one of postgresql, mysql or mariadb to a type's
    | services. Setup installs it (no port opened: it's reachable from the
    | server only), deploy points the app at it and makes its database and user,
    | health checks it runs. None of them: SQLite, a file in the app folder.
    |
    | A type of your own: start from one of these and change only what differs.
    */
    // 'types' => [
    //     'laravel-caddy' => ['services' => ['ssh', 'caddy', 'php*-fpm', 'cron', 'postgresql']],
    //     'laravel-worker' => ['like' => 'laravel-caddy', 'about' => 'queue workers, no website', 'services' => ['ssh', 'php*-fpm', 'cron']],
    // ],

    // Your own services, and the ports they open: 'any', 'admin', a source name below, or addresses.
    // 'services' => ['my-dashboard' => ['8080/tcp' => 'admin']],

    // Who logs in to set servers up (with sudo), and who owns and runs the app (no sudo).
    // 'security' => ['user' => 'admin'],
    // 'app' => ['user' => 'deploy'],

    // Who may connect, by name, besides SERVER_KIT_SSH_FROM ('admin') in .env.
    // 'firewall' => ['sources' => ['office' => ['203.0.113.10']]],

    // A phone message when these users log in: 'always', 'first-time' or false.
    // 'security' => ['login_alerts' => ['root' => 'always', 'admin' => 'always']],

    // The Laravel app on the server.
    // 'app' => [
    //     // Required before a deploy, and before git push (composer server hooks install).
    //     // false switches one off; a project's composer.json can't.
    //     'phpstan' => true,                       // likely bugs, level 5 at least
    //     'pint' => true,                          // formatting ('vendor/bin/pint' fixes it)
    //     'tests' => true,                         // your tests must pass
    //     'before_deploy' => 'auto',               // how tests run: 'auto', your own commands, or 'ci'
    //     'queue_workers' => 0,                    // queue workers setup runs as the app user
    //     'queue_command' => 'queue:work --sleep=3 --tries=3 --max-time=3600',   // or 'horizon'
    //     'queues' => null,                        // 'high,default': highest priority first
    //     'env' => ['LOG_LEVEL' => 'warning'],     // values the production .env must have
    //     'http_path' => '/up',                    // must answer 200
    //     'http_redirect' => true,                 // port 80 only redirects to https; false closes it
    // ],

    // PHP on the server: the minimum version, and extra packages (database drivers).
    // 'standards' => ['php' => ['version' => '8.4'], 'php_packages' => ['php-sqlite3']],


    // Offsite copies of the backups (composer server backups sets them up): true = required,
    // 'host' = your host's own backups are the copy. A restore must be tested every
    // SERVER_KIT_RESTORE_TEST_DAYS days (.env; default 30; 0 = never ask).
    // 'offsite' => 'host',

    // Scheduled jobs (systemd timers): the last run succeeded within this age.
    // 'jobs' => ['sensor-upload.service' => '15 minutes'],

    // Health checks: every standard check runs. Add your own here; when one may fail on a server: composer server excuse.
    // 'checks' => [
    //     'add' => [App\Health\QueueDepth::class],
    // ],

];
