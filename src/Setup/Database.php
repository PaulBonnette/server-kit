<?php

namespace PaulBonnette\ServerKit\Setup;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * The app's database comes from its type's services: postgresql, mysql or
 * mariadb there, and setup installs that database server (reachable from the
 * server itself only: the firewall opens no port for it) with PHP's driver,
 * deploy points the app at it (DB_CONNECTION) and makes its database and
 * user, and health checks it runs. None of them: SQLite, a file in the app.
 */
final class Database
{
    /** service => what it takes */
    public const SERVICES = [
        'postgresql' => ['name' => 'PostgreSQL', 'package' => 'postgresql', 'connection' => 'pgsql', 'php' => 'php-pgsql'],
        'mysql' => ['name' => 'MySQL', 'package' => 'mysql-server', 'connection' => 'mysql', 'php' => 'php-mysql'],
        'mariadb' => ['name' => 'MariaDB', 'package' => 'mariadb-server', 'connection' => 'mariadb', 'php' => 'php-mysql'],
    ];

    /** @param  list<string>  $services  why they can't be one server's services, or null */
    public static function problem(array $services): ?string
    {
        $databases = array_values(array_intersect($services, array_keys(self::SERVICES)));

        return count($databases) > 1
            ? 'lists '.implode(' and ', $databases).': a server has one database (or none, for SQLite).'
            : null;
    }

    /** The database service in the server's services (postgresql, mysql, mariadb), or null for SQLite. */
    public static function of(Server $server): ?string
    {
        foreach ((array) $server->setting('standards.services', []) as $service) {
            if (isset(self::SERVICES[$service])) {
                return $service;
            }
        }

        return null;
    }

    /** What Laravel calls it (DB_CONNECTION), or null for SQLite. */
    public static function connection(Server $server): ?string
    {
        $service = self::of($server);

        return $service === null ? null : self::SERVICES[$service]['connection'];
    }

    /** PHP's driver for it, e.g. php-pgsql, or null. */
    public static function phpPackage(Server $server): ?string
    {
        $service = self::of($server);

        return $service === null ? null : self::SERVICES[$service]['php'];
    }

    /** For setup's plan, or null. */
    public static function summary(Server $server): ?string
    {
        $service = self::of($server);

        return $service === null ? null : self::SERVICES[$service]['name'].' for the app, reachable from this server only (no port opened): deploy makes its database and user';
    }

    /** Install it and start it; '' when the server has none. Runs after Provision's prelude. */
    public static function install(Server $server): string
    {
        $service = self::of($server);
        if ($service === null) {
            return '';
        }
        $db = self::SERVICES[$service];
        $package = escapeshellarg($db['package']);
        $unit = escapeshellarg($service);

        // MySQL and MariaDB: apt would remove the one that is there, and the sites that use it would stop.
        $other = ['mysql' => 'mariadb', 'mariadb' => 'mysql'][$service] ?? null;
        $check = '';
        if ($other !== null) {
            $there = self::SERVICES[$other];
            $check = <<<SH
            if [ "\$(dpkg-query -W -f='\${db:Status-Status}' {$there['package']} 2>/dev/null)" = installed ]; then
              echo "error={$there['name']} is on this server already, and Ubuntu would remove it to install {$db['name']}: nothing was changed. Use it for this site too (SERVER_KIT_n_DATABASE={$other} in .env), or, when no site needs it any more, remove it first: sudo apt-get remove {$there['package']}"
              exit 1
            fi

            SH;
        }

        return $check.<<<SH
        apt_get install --no-install-recommends {$package} >/dev/null
        asroot systemctl enable --now {$unit} >/dev/null 2>&1 || true
        if ! asroot systemctl is-active -q {$unit}; then echo "error={$db['name']} did not start"; exit 1; fi
        echo "step={$db['name']} installed: reachable from this server only (the firewall opens no port for it)"
        SH;
    }
}
