<?php

namespace PaulBonnette\ServerKit;

use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * Copies of a server's backups somewhere else (an SFTP server, or S3-compatible storage such as DigitalOcean
 * Spaces), and the test that restores one. rclone does the copying on the server, as the app user: its settings
 * (and the secrets) are in /etc/server-kit/offsite-NAME.env, readable by that user only, never in your project.
 * A small script, /usr/local/sbin/server-kit-offsite-NAME, is what the nightly timer, health and the restore test all run.
 */
final class Offsite
{
    public const DEFAULT_KEEP_DAYS = 35;

    public const DEFAULT_RESTORE_DAYS = 30;

    /** 'required' (the default: health fails until a copy is set up) or 'host' (the host's own backups are the copy: health warns). */
    public static function mode(Server $server): string
    {
        return $server->setting('offsite', true) === 'host' ? 'host' : 'required';
    }

    /** How often a restore must have been tested; 0 = never asked (SERVER_KIT_RESTORE_TEST_DAYS in .env). */
    public static function restoreDays(Server $server): int
    {
        return max(0, (int) $server->setting('restore_test_days', self::DEFAULT_RESTORE_DAYS));
    }

    public static function envFile(Server $server): string
    {
        return "/etc/server-kit/offsite-{$server->name}.env";
    }

    public static function script(Server $server): string
    {
        return "/usr/local/sbin/server-kit-offsite-{$server->name}";
    }

    public static function unit(Server $server): string
    {
        return "server-kit-offsite-{$server->name}";
    }

    /** Where the last restore test wrote down how it went. */
    public static function stamp(Server $server): string
    {
        return "/var/lib/server-kit/restore-test-{$server->name}";
    }

    /** Why a value can't go in the settings file, or null. */
    public static function valueProblem(string $value): ?string
    {
        return preg_match("/['\\\\\\r\\n]/", $value) ? "it can't contain ' or \\ or a line break" : null;
    }

    /** @param  array<string, string>  $values */
    public static function envText(array $values): string
    {
        $text = '';
        foreach ($values as $key => $value) {
            $text .= "{$key}='{$value}'\n";
        }

        return $text;
    }

    /**
     * Settings for rclone's remote called "offsite", from what was asked.
     *
     * @param  array<string, string>  $answers  sftp: host, user, port, path. s3: endpoint, region, access_key, secret_key, path
     * @return array<string, string>
     */
    public static function settings(Server $server, string $kind, array $answers, string $files): array
    {
        $remote = fn (string $key, string $value) => ["RCLONE_CONFIG_OFFSITE_{$key}" => $value];
        $own = ['OFFSITE_KIND' => $kind, 'OFFSITE_PATH' => trim($answers['path'], '/'), 'OFFSITE_FILES' => $files, 'OFFSITE_KEEP_DAYS' => (string) self::DEFAULT_KEEP_DAYS];
        if ($kind === 'sftp') {
            return $own + $remote('TYPE', 'sftp') + $remote('HOST', $answers['host']) + $remote('USER', $answers['user'])
                + $remote('PORT', $answers['port']) + $remote('KEY_FILE', self::keyFile($server))
                + $remote('KNOWN_HOSTS_FILE', self::knownHosts($server));
        }
        $endpoint = $answers['endpoint'];
        $provider = $endpoint === '' ? 'AWS' : (str_contains($endpoint, 'digitaloceanspaces.com') ? 'DigitalOcean' : 'Other');

        return $own + $remote('TYPE', 's3') + $remote('PROVIDER', $provider) + $remote('ENDPOINT', $endpoint)
            + $remote('REGION', $answers['region']) + $remote('ACCESS_KEY_ID', $answers['access_key'])
            + $remote('SECRET_ACCESS_KEY', $answers['secret_key']) + $remote('NO_CHECK_BUCKET', 'true');
    }

    public static function keyFile(Server $server): string
    {
        return "/etc/server-kit/offsite-{$server->name}.key";
    }

    public static function knownHosts(Server $server): string
    {
        return "/etc/server-kit/offsite-{$server->name}.known_hosts";
    }

    /** The script the timer, health and the restore test run: sync, list, fetch DIR, test. */
    public static function runner(Server $server): string
    {
        $env = self::envFile($server);
        $dir = Backups::pathScript($server);

        return <<<SH
        #!/bin/sh
        # Written by server-kit (composer server backups): copies this server's backups offsite. Settings: {$env}
        set -eu
        set -a; . {$env}; set +a
        export RCLONE_CONFIG=/dev/null
        rc() { rclone --contimeout 30s --retries 3 --low-level-retries 3 "\$@"; }
        remote="offsite:\$OFFSITE_PATH"
        case "\${1:-}" in
          sync)
            {$dir}
            [ -d "\$p" ] || { echo "no backup folder yet: \$p"; exit 1; }
            rc copy "\$p" "\$remote" --include "\$OFFSITE_FILES"
            # Old copies go, but only while newer ones are arriving: never the last backup.
            recent=\$(rc lsf "\$remote" -R --files-only --include "\$OFFSITE_FILES" --max-age 3d | wc -l)
            if [ "\$recent" -gt 0 ]; then rc delete "\$remote" --include "\$OFFSITE_FILES" --min-age "\${OFFSITE_KEEP_DAYS}d"; fi
            ;;
          list) rc lsjson "\$remote" -R --files-only --include "\$OFFSITE_FILES" ;;
          fetch)
            newest=\$(rc lsf "\$remote" -R --files-only --include "\$OFFSITE_FILES" --format tp --separator ';' | sort | tail -1 | cut -d';' -f2-)
            [ -n "\$newest" ] || { echo "nothing offsite to fetch"; exit 1; }
            rc copyto "\$remote/\$newest" "\$2/\$(basename "\$newest")"
            echo "fetched=\$2/\$(basename "\$newest")"
            ;;
          test) rc mkdir "\$remote" && rc lsf "\$remote" >/dev/null && echo "reachable=yes" ;;
          *) echo "usage: \$0 sync|list|fetch DIR|test" >&2; exit 2 ;;
        esac
        SH;
    }

    /** What systemd runs every night, after the 03:00 backup. */
    public static function units(Server $server): array
    {
        $user = Provision::appUser($server);
        $script = self::script($server);
        $name = $server->name;

        return [
            'service' => implode("\n", [
                '[Unit]',
                "Description=Copy {$name}'s backups offsite (server-kit)",
                'After=network-online.target',
                'Wants=network-online.target',
                '',
                '[Service]',
                'Type=oneshot',
                "User={$user}",
                "ExecStart={$script} sync",
            ])."\n",
            'timer' => implode("\n", [
                '[Unit]',
                "Description=Copy {$name}'s backups offsite every night (server-kit)",
                '',
                '[Timer]',
                'OnCalendar=*-*-* 04:00:00',
                'Persistent=true',
                '',
                '[Install]',
                'WantedBy=timers.target',
            ])."\n",
        ];
    }

    /**
     * Put the offsite copy on the server: rclone, the settings (when given), the script, the timer. Safe to run again.
     * Prints the public key of an SFTP login, for you to give to the storage.
     *
     * @param  ?string  $envText  null keeps the settings that are there
     * @param  ?array{host: string, port: string}  $sftp  make a key and learn the host's identity
     */
    public static function install(Server $server, ?string $envText, ?array $sftp): string
    {
        $user = escapeshellarg(Provision::appUser($server));
        $env = escapeshellarg(self::envFile($server));
        $key = escapeshellarg(self::keyFile($server));
        $known = escapeshellarg(self::knownHosts($server));
        $script = escapeshellarg(self::script($server));
        $units = self::units($server);
        $unit = self::unit($server);
        $service = escapeshellarg($units['service']);
        $timer = escapeshellarg($units['timer']);
        $runner = escapeshellarg(self::runner($server));

        $sh = <<<SH
        set -e
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        a={$user}
        id "\$a" >/dev/null 2>&1 || { echo "error=the app user \$a doesn't exist yet: composer server setup {$server->name}"; exit 1; }
        g=\$(id -gn "\$a")
        if ! command -v rclone >/dev/null; then
          asroot env DEBIAN_FRONTEND=noninteractive apt-get install -y -q rclone >/dev/null
          echo "step=rclone installed"
        fi
        asroot install -d -m 755 /etc/server-kit /var/lib/server-kit

        SH;

        if ($sftp !== null) {
            $host = escapeshellarg($sftp['host']);
            $port = escapeshellarg($sftp['port']);
            $sh .= <<<SH
            if ! asroot test -f {$key}; then
              asroot ssh-keygen -q -t ed25519 -N '' -C "server-kit offsite {$server->name}" -f {$key}
              asroot chown root:"\$g" {$key}; asroot chmod 640 {$key}
              echo "step=made a login key for the SFTP server"
            fi
            asroot ssh-keyscan -T 10 -p {$port} {$host} 2>/dev/null | asroot tee {$known} >/dev/null
            if ! asroot test -s {$known}; then echo "error=couldn't reach {$sftp['host']} on port {$sftp['port']}: is the address right, and does it accept connections from this server?"; exit 1; fi
            echo "step={$sftp['host']} is trusted by the name it answered with now (its host key is saved)"
            echo "publickey=\$(asroot cat {$key}.pub)"

            SH;
        }
        if ($envText !== null) {
            $text = escapeshellarg($envText);
            $sh .= <<<SH
            printf '%s' {$text} | asroot tee {$env} >/dev/null
            asroot chown root:"\$g" {$env}; asroot chmod 640 {$env}
            echo "step=settings saved (readable by \$a only)"

            SH;
        }
        $sh .= <<<SH
        asroot test -f {$env} || { echo "error=no offsite settings yet: composer server backups --offsite --server={$server->name}"; exit 1; }
        printf '%s\\n' {$runner} | asroot tee {$script} >/dev/null; asroot chmod 755 {$script}
        printf '%s' {$service} | asroot tee /etc/systemd/system/{$unit}.service >/dev/null
        printf '%s' {$timer} | asroot tee /etc/systemd/system/{$unit}.timer >/dev/null
        asroot systemctl daemon-reload
        asroot systemctl enable --now {$unit}.timer >/dev/null 2>&1
        echo "step=copies go offsite every night at 04:00 ({$unit}.timer)"
        SH;

        return $sh;
    }

    /**
     * Checks one backup file and says how it went: result=ok|failed and detail=... A zip from
     * spatie/laravel-backup has its database dump loaded into a throwaway SQLite database
     * (other databases: the dump is read for its tables and its ending). Needs unzip; sqlite3 when SQLite.
     * $f is the file.
     */
    public static function verify(bool $full = false): string
    {
        $needEnv = $full ? '1' : '0';

        return "needenv={$needEnv}\n".<<<'SH'
        verdict() { echo "result=$1"; echo "detail=$2"; exit 0; }
        [ -s "$f" ] || verdict failed "the backup is empty: $f"
        t=$(mktemp -d); trap 'rm -rf "$t"' EXIT
        case "$f" in
          *.zip)
            command -v unzip >/dev/null || verdict failed "unzip isn't installed: sudo apt-get install unzip"
            unzip -tqq "$f" >/dev/null 2>&1 || verdict failed "the zip is damaged: $(basename "$f")"
            files=$(unzip -Z1 "$f" | grep -vc '/$' || true)
            dump=$(unzip -Z1 "$f" | grep -E '(^|/)db-dumps/[^/]+\.sql(\.gz)?$' | head -1 || true)
            if [ -z "$dump" ]; then
              [ "$needenv" = 1 ] && verdict failed "the backup has no database dump inside ($files files): composer server backups"
              verdict ok "the zip is intact ($files files; no database dump inside)"
            fi
            if [ "$needenv" = 1 ] && ! unzip -Z1 "$f" | grep -qE '(^|/)\.env$'; then
              verdict failed "the backup has the database but not .env: without APP_KEY its encrypted data can't be read. composer server backups"
            fi
            case "$dump" in *.gz) unzip -p "$f" "$dump" | gunzip > "$t/dump.sql" 2>/dev/null ;; *) unzip -p "$f" "$dump" > "$t/dump.sql" ;; esac
            [ -s "$t/dump.sql" ] || verdict failed "the database dump inside is empty: $dump"
            tables=$(grep -ciE '^[[:space:]]*CREATE TABLE' "$t/dump.sql" || true)
            [ "$tables" -gt 0 ] || verdict failed "the database dump has no tables: $dump"
            case "$(basename "$dump")" in
              sqlite*)
                if command -v sqlite3 >/dev/null; then
                  sqlite3 "$t/restored.db" < "$t/dump.sql" 2>"$t/err" || verdict failed "SQLite couldn't load the dump: $(head -c 200 "$t/err")"
                  [ "$(sqlite3 "$t/restored.db" 'PRAGMA integrity_check;')" = ok ] || verdict failed "the restored SQLite database is damaged"
                  rows=0
                  for tb in $(sqlite3 "$t/restored.db" "select name from sqlite_master where type='table' and name not like 'sqlite_%'"); do
                    rows=$((rows + $(sqlite3 "$t/restored.db" "select count(*) from \"$tb\"")))
                  done
                  verdict ok "restored into a new SQLite database: $tables tables, $rows rows"
                fi
                verdict ok "the dump lists $tables tables (sqlite3 isn't installed, so it wasn't loaded: composer server setup)"
                ;;
            esac
            verdict ok "the dump lists $tables tables (read, not loaded: only a SQLite dump is loaded)"
            ;;
          *.sqlite|*.sqlite3|*.db)
            if command -v sqlite3 >/dev/null; then
              [ "$(sqlite3 "$f" 'PRAGMA integrity_check;' 2>&1)" = ok ] || verdict failed "the SQLite file is damaged: $(basename "$f")"
              n=$(sqlite3 "$f" "select count(*) from sqlite_master where type='table' and name not like 'sqlite_%'")
            elif command -v python3 >/dev/null; then
              r=$(python3 -c 'import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); print(c.execute("pragma integrity_check").fetchone()[0], c.execute("select count(*) from sqlite_master where type=\"table\" and name not like \"sqlite_%\"").fetchone()[0])' "$f" 2>&1) || verdict failed "SQLite couldn't open it: $(printf '%s' "$r" | tail -1 | head -c 200)"
              [ "${r%% *}" = ok ] || verdict failed "the SQLite file is damaged: $(basename "$f")"
              n=${r##* }
            else
              verdict ok "the file is there and not empty (no sqlite3 or python3 to open it)"
            fi
            [ "$n" -gt 0 ] || verdict failed "the SQLite file has no tables: $(basename "$f")"
            verdict ok "opened as a SQLite database: $n tables"
            ;;
          *.tar.gz|*.tgz) tar -tzf "$f" >/dev/null 2>&1 || verdict failed "the archive is damaged: $(basename "$f")"; verdict ok "the archive is intact" ;;
          *.gz) gzip -t "$f" 2>/dev/null || verdict failed "the file is damaged: $(basename "$f")"; verdict ok "the file is intact" ;;
          *.sql) grep -qiE 'CREATE TABLE|INSERT INTO' "$f" || verdict failed "the dump has no tables"; verdict ok "the dump has tables" ;;
          *) verdict ok "the file is there and not empty (its kind isn't one server-kit can look inside)" ;;
        esac
        SH;
    }

    /**
     * The restore test on the server: take the newest copy (offsite when it is set up, else on the server),
     * check it with verify(), and write the result for health.
     */
    public static function restoreTest(Server $server, bool $offsite): string
    {
        $user = escapeshellarg(Provision::appUser($server));
        $script = escapeshellarg(self::script($server));
        $stamp = escapeshellarg(self::stamp($server));
        // Our own nightly backup holds the database and the files with .env; a job of your own is only checked to be whole.
        $verify = self::verify(Backups::spatie(Backups::folder($server)));
        $files = (string) (Backups::settings($server)['files'] ?? '');
        $name = $files === '' ? '' : ' -name '.escapeshellarg($files);

        if ($offsite) {
            $get = <<<SH
            mkdir "\$w/dl"; asroot chown {$user} "\$w/dl"
            out=\$(asroot runuser -u {$user} -- {$script} fetch "\$w/dl" 2>&1) || { echo "result=failed"; echo "detail=couldn't fetch a copy from offsite: \$(printf '%s' "\$out" | tail -1 | head -c 200)"; exit 0; }
            f=\$(asroot find "\$w/dl" -type f | head -1)
            where=offsite
            SH;
        } else {
            $dir = Backups::pathScript($server);
            $get = <<<SH
            {$dir}
            f=\$( (asroot find "\$p" -type f{$name} -printf '%T@ %p\\n' 2>/dev/null) | sort -n | tail -1 | cut -d' ' -f2-)
            [ -n "\$f" ] || { echo "result=failed"; echo "detail=no backup to restore in \$p"; exit 0; }
            where=on-the-server
            SH;
        }

        return <<<SH
        set -u
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        w=\$(mktemp -d); trap 'asroot rm -rf "\$w"' EXIT
        {$get}
        # Checked from a copy this user can read: backups are readable by the app user only.
        mkdir "\$w/copy"; asroot cat "\$f" > "\$w/copy/\$(basename "\$f")" && f="\$w/copy/\$(basename "\$f")"
        r=\$( {$verify}
        )
        echo "where=\$where"
        echo "file=\$(basename "\$f")"
        printf '%s\\n' "\$r"
        res=\$(printf '%s\\n' "\$r" | sed -n 's/^result=//p' | head -1); det=\$(printf '%s\\n' "\$r" | sed -n 's/^detail=//p' | head -1)
        asroot install -d -m 755 /var/lib/server-kit
        printf 'ts=%s\\nresult=%s\\nwhere=%s\\ndetail=%s\\n' "\$(date +%s)" "\$res" "\$where" "\$det" | asroot tee {$stamp} >/dev/null
        SH;
    }
}
