<?php

namespace PaulBonnette\ServerKit\Setup;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Give a Laravel server another name (alias) on the server itself: its web server's site file and password file,
 * its queue workers, the name in login alerts, and the hostname. Nothing else there carries the alias: not the
 * app's folder, its .env, the uploads or the database. Everything that was changed is put back when a step fails.
 */
final class Rename
{
    /** Whether the hostname is renamed too, as Provision::hostnameFor: only one that follows the alias, and not one reached by its .local name. */
    public static function renamesHostname(Server $server): bool
    {
        return $server->setting('hostname', true) === true && ! str_ends_with(strtolower($server->host), '.local');
    }

    /**
     * Read only, before asking: database=NAME (TYPE) as the app's own .env on the server has it, nothing when
     * there is no .env yet. Never a user or password: from a DB_URL only the host and the name are taken.
     */
    public static function database(Server $server): string
    {
        return Provision::prelude().strtr(<<<'SH'
        d=__APP__; ! asroot test -d "$d/current" || d="$d/current"
        if asroot test -f "$d/.env"; then
          # The last KEY= line, without its quotes, or without the comment after it.
          envval() { asroot sed -n "s/^$1=//p" "$d/.env" | tail -1 | tr -d '\r' | sed -E "s/^\"([^\"]*)\".*/\1/; t; s/^'([^']*)'.*/\1/; t; s/[[:space:]]+#.*//; s/[[:space:]]+\$//"; }
          conn=$(envval DB_CONNECTION); db=$(envval DB_DATABASE); host=$(envval DB_HOST); url=$(envval DB_URL)
          if [ -n "$url" ] && [ "${conn:-sqlite}" != sqlite ]; then
            rest=${url#*://}; rest=${rest%%\?*}
            case "$rest" in */*) db=${rest##*/}; rest=${rest%/*} ;; esac
            host=${rest##*@}; host=${host%:*}
          fi
          case "${conn:-sqlite}" in
            sqlite)
              type=SQLite; host=; db=${db:-$d/database/database.sqlite}
              case "$db" in /*|:memory:) ;; *) db="$d/$db" ;; esac ;;
            pgsql) type=PostgreSQL ;;
            mysql) type=MySQL ;;
            mariadb) type=MariaDB ;;
            *) type=$conn ;;
          esac
          case "$host" in ''|127.0.0.1|localhost|::1) ;; *) type="$type on $host" ;; esac
          echo "database=${db:-no DB_DATABASE in its .env} ($type)"
        fi
        SH, ['__APP__' => escapeshellarg((string) $server->path)]);
    }

    /** Why this server can't be renamed, or null. */
    public static function problem(Server $server): ?string
    {
        return match (true) {
            $server->app !== 'laravel' => "{$server->name} is a {$server->type} server: its Linux user, folders or backups can carry its name, so server-kit can't rename it yet.",
            (string) $server->setting('backup_to', '') !== '' => "{$server->name} sends its backups to ".$server->setting('backup_to').', which files them under its name, so server-kit can\'t rename it yet.',
            default => null,
        };
    }

    /** @param  Server  $server  the server; only its settings count, not its name */
    public static function script(Server $server, string $old, string $new): string
    {
        foreach ([$old, $new] as $name) {
            if (($problem = Server::aliasProblem($name)) !== null) {
                throw new InvalidArgumentException($problem);
            }
        }
        $hostname = self::renamesHostname($server) ? 'yes' : 'no';

        return Provision::prelude().strtr(<<<'SH'
        o=__OLD__; n=__NEW__; hostname=__HOSTNAME__; app=__APP__
        caddy=/etc/caddy/sites; nginx=/etc/nginx; units=/etc/systemd/system; alert=__ALERT__
        # Renamed already (the connection broke before this computer heard of it): this app is there under the new name.
        if ! asroot test -e "$caddy/$o.caddy" && ! asroot test -e "$nginx/conf.d/server-kit-$o.conf" \
          && asroot grep -qsF -e "root * $app/public" -e "root * $app/current/public" -e "root $app/public;" -e "root $app/current/public;" "$caddy/$n.caddy" "$nginx/conf.d/server-kit-$n.conf"; then
          echo "step=the server has the name $n already"; echo "renamed=yes"; exit 0
        fi
        for f in "$caddy/$n.caddy" "$nginx/conf.d/server-kit-$n.conf" "$nginx/server-kit-$n.htpasswd" "$units/server-kit-queue-$n@.service"; do
          if asroot test -e "$f"; then echo "error=the name $n is already used on this server ($f). Nothing was changed: choose another name"; exit 1; fi
        done

        tmp=$(asroot mktemp -d); moved=; edited=; stopped=; started=; host=no; web=; ok=no
        put_back() {
          set +e
          for i in $started; do asroot systemctl disable -q --now "server-kit-queue-$n@$i.service"; done
          for m in $moved; do asroot cp -p "$tmp/$(basename "${m%%|*}")" "${m%%|*}" && asroot rm -f "${m##*|}" || bad=1; done
          [ -z "$edited" ] || asroot cp -p "$tmp/$(basename "$edited")" "$edited" || bad=1
          if [ -n "$stopped" ]; then asroot systemctl daemon-reload; for i in $stopped; do asroot systemctl enable -q --now "server-kit-queue-$o@$i.service"; done; fi
          [ -z "$web" ] || asroot systemctl reload "$web"
          if [ "$host" = yes ]; then asroot hostnamectl set-hostname "$o"; asroot sed -i "s/^127\.0\.1\.1[[:space:]].*/127.0.1.1 $o/" /etc/hosts; fi
        }
        finish() {
          code=$?
          trap - EXIT HUP INT TERM
          if [ "$ok" != yes ]; then
            [ "$code" != 0 ] || code=1
            bad=; put_back >/dev/null 2>&1
            if [ -n "$bad" ]; then
              echo "error=${why:-a step failed}, and not every file could be put back. The old ones are kept on the server in $tmp"
              exit "$code"
            fi
            echo "error=${why:-a step failed}. The name $o was put back on the server"
          fi
          asroot rm -rf "$tmp"
          exit "$code"
        }
        trap finish EXIT
        trap 'exit 1' HUP INT TERM
        # move FROM TO SED: a changed copy under the new name; the old one is kept in $tmp until the end.
        move() {
          asroot cp -p "$1" "$tmp/"
          moved="$moved $1|$2"
          asroot cp -p "$1" "$2"
          asroot sed -i -E "$3" "$2"
          asroot rm -f "$1"
        }

        if asroot test -f "$caddy/$o.caddy"; then
          why="Caddy's settings could not be renamed"
          web=caddy
          move "$caddy/$o.caddy" "$caddy/$n.caddy" "/^#/s/\b$o\b/$n/g"
          dnsenv=$(asroot cat /etc/caddy/dns.env 2>/dev/null || true)
          if ! out=$(asroot runuser -u caddy -- env $dnsenv caddy validate --adapter caddyfile --config /etc/caddy/Caddyfile 2>&1); then
            why="Caddy doesn't accept its settings: $(printf '%s' "$out" | tail -1)"; exit 1
          fi
          asroot systemctl reload caddy
          echo "step=web server: $n.caddy (was $o.caddy), tested and reloaded; the site stayed up"
        fi
        if asroot test -f "$nginx/conf.d/server-kit-$o.conf"; then
          why="nginx's settings could not be renamed"
          web=nginx
          if asroot test -f "$nginx/server-kit-$o.htpasswd"; then move "$nginx/server-kit-$o.htpasswd" "$nginx/server-kit-$n.htpasswd" ''; fi
          move "$nginx/conf.d/server-kit-$o.conf" "$nginx/conf.d/server-kit-$n.conf" "/^#/s/\b$o\b/$n/g; s/server-kit-$o\.htpasswd/server-kit-$n.htpasswd/g; s/\bsk_auth_$o\b/sk_auth_$n/g"
          if ! out=$(asroot nginx -t 2>&1); then why="nginx doesn't accept its settings: $(printf '%s' "$out" | grep -m1 emerg || printf '%s' "$out" | tail -1)"; exit 1; fi
          asroot systemctl reload nginx
          echo "step=web server: server-kit-$n.conf (was server-kit-$o.conf), tested and reloaded; the site stayed up"
        fi

        unit="$units/server-kit-queue-$o@.service"
        if asroot test -f "$unit"; then
          why="the queue workers could not be renamed"
          workers=$(ls "$units/multi-user.target.wants/" 2>/dev/null | sed -n "s/^server-kit-queue-$o@\([0-9][0-9]*\)\.service$/\1/p")
          for i in $workers; do stopped="$stopped $i"; asroot systemctl disable -q --now "server-kit-queue-$o@$i.service"; done   # each finishes its job first
          move "$unit" "$units/server-kit-queue-$n@.service" "/^Description=/s/ of $o / of $n /"
          asroot systemctl daemon-reload
          for i in $workers; do started="$started $i"; asroot systemctl enable -q --now "server-kit-queue-$n@$i.service"; done
          echo "step=queue workers: server-kit-queue-$n (were server-kit-queue-$o)"
        fi

        if asroot grep -qx "NAME='$o'" "$alert" 2>/dev/null; then
          why="the login alerts could not be renamed"
          asroot cp -p "$alert" "$tmp/"; edited="$alert"
          asroot sed -i "s/^NAME='$o'$/NAME='$n'/" "$alert"
          echo "step=login alerts say $n"
        fi

        if [ "$hostname" = yes ] && [ "$(hostname)" = "$o" ]; then
          why="the hostname could not be changed"
          host=yes
          # /etc/hosts first, so sudo can resolve the new name as soon as it is set.
          if grep -q '^127\.0\.1\.1[[:space:]]' /etc/hosts; then asroot sed -i "s/^127\.0\.1\.1[[:space:]].*/127.0.1.1 $n/" /etc/hosts
          else echo "127.0.1.1 $n" | asroot tee -a /etc/hosts >/dev/null; fi
          asroot hostnamectl set-hostname "$n"
          echo "step=hostname $n: the prompt shows it from the next login"
        fi
        ok=yes
        echo "renamed=yes"
        SH, ['__OLD__' => escapeshellarg($old), '__NEW__' => escapeshellarg($new), '__HOSTNAME__' => $hostname, '__APP__' => escapeshellarg((string) $server->path), '__ALERT__' => LoginAlerts::CONF]);
    }
}
