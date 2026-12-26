<?php

namespace PaulBonnette\ServerKit;

use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * Copies of a server's backups somewhere else, and the test that restores one. spatie/laravel-backup does the
 * copying: it writes each backup to every disk in its destination, and 'backup-sftp' and 'backup-s3' (S3 and
 * S3-compatible storage such as DigitalOcean Spaces) are disks that read their settings from the server's .env
 * (BACKUP_OFFSITE=sftp|s3, BACKUP_SFTP_*, BACKUP_S3_*): the logins live there, never in your project.
 */
final class Offsite
{
    public const DEFAULT_RESTORE_DAYS = 30;

    /** kind => the Composer package its disk needs. */
    public const PACKAGES = [
        'sftp' => 'league/flysystem-sftp-v3',
        's3' => 'league/flysystem-aws-s3-v3',
    ];

    /** 'required' (the default: health fails until a copy is set up) or 'host' (the host's own backups are the copy: health warns). */
    public static function mode(Server $server): string
    {
        return $server->setting('offsite', true) === 'host' ? 'host' : 'required';
    }

    /** How often a restore must have been tested; 1 day at least, else the standard (SERVER_KIT_RESTORE_TEST_DAYS in .env). */
    public static function restoreDays(Server $server): int
    {
        $days = (int) $server->setting('restore_test_days', self::DEFAULT_RESTORE_DAYS);

        return $days < 1 ? self::DEFAULT_RESTORE_DAYS : $days;
    }

    /** Where the last restore test wrote down how it went. */
    public static function stamp(Server $server): string
    {
        return "/var/lib/server-kit/restore-test-{$server->name}";
    }

    /** Why a value can't go in the .env, or null. */
    public static function valueProblem(string $value): ?string
    {
        return preg_match('/[\r\n\0]/', $value) ? "it can't contain a line break" : null;
    }

    /**
     * The .env lines for one kind of storage.
     *
     * @param  array<string, string>  $answers  sftp: host, user, port, root, key, fingerprint. s3: endpoint, region, access_key, secret_key, bucket
     * @return array<string, string>
     */
    public static function env(string $kind, array $answers): array
    {
        if ($kind === 'sftp') {
            return [
                'BACKUP_OFFSITE' => 'sftp',
                'BACKUP_SFTP_HOST' => $answers['host'],
                'BACKUP_SFTP_USERNAME' => $answers['user'],
                'BACKUP_SFTP_PORT' => $answers['port'],
                'BACKUP_SFTP_ROOT' => $answers['root'],
                'BACKUP_SFTP_PRIVATE_KEY' => $answers['key'],
                'BACKUP_SFTP_HOST_FINGERPRINT' => $answers['fingerprint'],
            ];
        }

        return [
            'BACKUP_OFFSITE' => 's3',
            'BACKUP_S3_ENDPOINT' => $answers['endpoint'],
            'BACKUP_S3_REGION' => $answers['region'],
            'BACKUP_S3_KEY' => $answers['access_key'],
            'BACKUP_S3_SECRET' => $answers['secret_key'],
            'BACKUP_S3_BUCKET' => $answers['bucket'],
        ];
    }

    /** The two disks, to go in config/filesystems.php. */
    public static function disks(): string
    {
        return <<<'PHP'
                // server-kit: where backups are copied offsite (composer server backups --offsite). Values come from .env.
                'backup-sftp' => [
                    'driver' => 'sftp',
                    'host' => env('BACKUP_SFTP_HOST'),
                    'username' => env('BACKUP_SFTP_USERNAME'),
                    'privateKey' => env('BACKUP_SFTP_PRIVATE_KEY'),
                    'port' => (int) env('BACKUP_SFTP_PORT', 22),
                    'root' => env('BACKUP_SFTP_ROOT', '/'),
                    'hostFingerprint' => env('BACKUP_SFTP_HOST_FINGERPRINT'),
                    'timeout' => 30,
                    'throw' => true,
                ],
                'backup-s3' => [   // Amazon S3, or DigitalOcean Spaces and others with BACKUP_S3_ENDPOINT
                    'driver' => 's3',
                    'key' => env('BACKUP_S3_KEY'),
                    'secret' => env('BACKUP_S3_SECRET'),
                    'region' => env('BACKUP_S3_REGION'),
                    'bucket' => env('BACKUP_S3_BUCKET'),
                    'endpoint' => env('BACKUP_S3_ENDPOINT') ?: null,
                    'throw' => true,
                ],

        PHP;
    }

    /** config/filesystems.php with the two disks added, or null when it isn't shaped like Laravel's. */
    public static function patchFilesystems(string $code): ?string
    {
        if (str_contains($code, "'backup-sftp'")) {
            return $code;
        }
        if (! preg_match("/'disks'\\s*=>\\s*\\[[ \\t]*\\n/", $code, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $at = $m[0][1] + strlen($m[0][0]);

        return substr($code, 0, $at).self::disks()."\n".substr($code, $at);
    }

    /** What the backup's destination disks become: the server's own, and the offsite one when .env names it. */
    public const DESTINATION = "'local', ...(env('BACKUP_OFFSITE') ? ['backup-'.env('BACKUP_OFFSITE')] : []),";

    /** config/backup.php with the offsite disk in its destination, or null when that has been changed by hand. */
    public static function patchBackupConfig(string $code): ?string
    {
        if (str_contains($code, 'BACKUP_OFFSITE')) {
            return $code;
        }
        $at = strpos($code, "'destination'");
        if ($at === false || ! preg_match("/'disks'\\s*=>\\s*\\[([^\\]\\[]*)\\]/", $code, $m, PREG_OFFSET_CAPTURE, $at)) {
            return null;
        }
        // Only the plain list the package ships with: 'local' and nothing else.
        if (! preg_match("/^\\s*'local',?\\s*\$/", $m[1][0])) {
            return null;
        }

        return substr($code, 0, $m[1][1])."\n            ".self::DESTINATION."\n        ".substr($code, $m[1][1] + strlen($m[1][0]));
    }

    /** The .env.example lines that tell the next person what the offsite values are. */
    public static function exampleLines(): string
    {
        return "\n# Offsite copies of the backups (set on the server by: composer server backups --offsite)\n"
            ."# BACKUP_OFFSITE=sftp   (BACKUP_SFTP_HOST, _USERNAME, _PORT, _ROOT, _PRIVATE_KEY, _HOST_FINGERPRINT)\n"
            ."# BACKUP_OFFSITE=s3     (BACKUP_S3_ENDPOINT, _REGION, _KEY, _SECRET, _BUCKET; Spaces: endpoint https://nyc3.digitaloceanspaces.com)\n"
            ."BACKUP_OFFSITE=\n";
    }

    /** Shell that sets $a (the app user) and $app (its folder). */
    private static function inApp(Server $server): string
    {
        $path = escapeshellarg((string) $server->path);
        $user = escapeshellarg(Provision::appUser($server));

        return "a={$user}; app={$path}; [ -d \"\$app/current\" ] && app=\"\$app/current\"\n";
    }

    private const BOOT = <<<'PHP'
        require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $disks = array_values(array_diff((array) config('backup.backup.destination.disks', []), ['local']));
        PHP;

    /** @param  string  $code  PHP that runs in the booted app, with $disks as the offsite disks; shell-quoted */
    private static function php(string $code): string
    {
        return escapeshellarg((string) preg_replace('/\s+/', ' ', self::BOOT."\n".$code));
    }

    /** The offsite disks and the zip files on them, as one line: offsite={"disks":[],"files":[{"path":..,"size":..,"time":..}]} */
    public static function listCommand(Server $server): string
    {
        $code = self::php(<<<'PHP'
        $out = ['disks' => $disks, 'files' => []];
        foreach ($disks as $disk) {
            try {
                $s = \Illuminate\Support\Facades\Storage::disk($disk);
                foreach ($s->allFiles() as $f) {
                    if (str_ends_with($f, '.zip')) { $out['files'][] = ['path' => $f, 'size' => $s->size($f), 'time' => $s->lastModified($f)]; }
                }
            } catch (\Throwable $e) { $out['error'] = substr($e->getMessage(), 0, 300); }
        }
        echo 'offsite='.json_encode($out).PHP_EOL;
        PHP);

        return 'asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }'."\n".self::inApp($server)
            ."out=\$(cd \"\$app\" && asroot runuser -u \"\$a\" -- php -r {$code} 2>&1)\n"
            ."printf '%s\\n' \"\$out\" | grep -m1 '^offsite=' || echo \"failed=\$(printf '%s' \"\$out\" | tail -1 | head -c 200)\"";
    }

    /**
     * Checks one backup file and says how it went: result=ok|failed and detail=... $f is the file. The zip must
     * be whole and hold the database dump and .env (without APP_KEY encrypted data can't be read). A SQLite dump
     * is loaded into a throwaway database; for other databases the dump is read for its tables.
     */
    public static function verify(): string
    {
        return <<<'SH'
        verdict() { echo "result=$1"; echo "detail=$2"; exit 0; }
        [ -s "$f" ] || verdict failed "the backup is empty: $f"
        t=$(mktemp -d); trap 'rm -rf "$t"' EXIT
        command -v unzip >/dev/null || verdict failed "unzip isn't installed: sudo apt-get install unzip"
        unzip -tqq "$f" >/dev/null 2>&1 || verdict failed "the zip is damaged: $(basename "$f")"
        files=$(unzip -Z1 "$f" | grep -vc '/$' || true)
        dump=$(unzip -Z1 "$f" | grep -E '(^|/)db-dumps/[^/]+\.sql(\.gz)?$' | head -1 || true)
        [ -n "$dump" ] || verdict failed "the backup has no database dump inside ($files files): composer server backups"
        unzip -Z1 "$f" | grep -qE '(^|/)\.env$' || verdict failed "the backup has the database but not .env: without APP_KEY its encrypted data can't be read. composer server backups"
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
              verdict ok "restored into a new SQLite database: $tables tables, $rows rows, $files files with .env"
            fi
            verdict ok "the dump lists $tables tables, $files files with .env (sqlite3 isn't installed, so it wasn't loaded: composer server setup)"
            ;;
        esac
        verdict ok "the dump lists $tables tables, $files files with .env (read, not loaded: only a SQLite dump is loaded)"
        SH;
    }

    /**
     * The restore test on the server: take the newest copy (from offsite when the app has an offsite disk, else
     * on the server), check it with verify(), and write the result for health.
     */
    public static function restoreTest(Server $server): string
    {
        $stamp = escapeshellarg(self::stamp($server));
        $verify = self::verify();
        $dir = Backups::pathScript($server);
        $fetch = self::php(<<<'PHP'
        if (! $disks) { echo 'where=local'.PHP_EOL; exit; }
        $s = \Illuminate\Support\Facades\Storage::disk($disks[0]); $best = null; $newest = 0;
        foreach ($s->allFiles() as $f) { if (str_ends_with($f, '.zip') && $s->lastModified($f) >= $newest) { $best = $f; $newest = $s->lastModified($f); } }
        if (! $best) { echo 'error=there is nothing offsite yet'.PHP_EOL; exit(1); }
        $to = $argv[1].'/'.basename($best); $out = fopen($to, 'wb'); stream_copy_to_stream($s->readStream($best), $out); fclose($out);
        echo 'fetched='.$to.PHP_EOL;
        PHP);

        return self::inApp($server).<<<SH
        set -u
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        w=\$(mktemp -d); trap 'asroot rm -rf "\$w"' EXIT
        mkdir "\$w/dl"; asroot chown "\$a" "\$w/dl"
        out=\$(cd "\$app" && asroot runuser -u "\$a" -- php -r {$fetch} -- "\$w/dl" 2>&1) || true
        if printf '%s\\n' "\$out" | grep -q '^where=local'; then
          where=on-the-server
          {$dir}
          f=\$( (asroot find "\$p" -type f -name '*.zip' -printf '%T@ %p\\n' 2>/dev/null) | sort -n | tail -1 | cut -d' ' -f2-)
          [ -n "\$f" ] || { echo "result=failed"; echo "detail=no backup to restore in \$p"; exit 0; }
        elif f=\$(printf '%s\\n' "\$out" | sed -n 's/^fetched=//p' | tail -1) && [ -n "\$f" ]; then
          where=offsite
        else
          echo "result=failed"; echo "detail=couldn't fetch a copy from offsite: \$(printf '%s' "\$out" | tail -1 | head -c 200)"; exit 0
        fi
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

    /**
     * A login key for an SFTP server, made on the server for the app user (it stays there), and the host's fingerprint.
     * Prints publickey=, key= and fingerprint=.
     */
    public static function sftpKey(Server $server, string $host, string $port): string
    {
        $user = escapeshellarg(Provision::appUser($server));
        $h = escapeshellarg($host);
        $p = escapeshellarg($port);

        return <<<SH
        set -e
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        a={$user}
        home=\$(getent passwd "\$a" | cut -d: -f6)
        k="\$home/.ssh/backup_ed25519"
        asroot install -d -m 700 -o "\$a" -g "\$(id -gn "\$a")" "\$home/.ssh"
        if ! asroot test -f "\$k"; then
          asroot runuser -u "\$a" -- ssh-keygen -q -t ed25519 -N '' -C "server-kit backups" -f "\$k"
          echo "step=made a login key for the SFTP server, for the app user"
        fi
        echo "key=\$k"
        echo "publickey=\$(asroot cat "\$k.pub")"
        fp=\$(ssh-keyscan -T 10 -t ed25519 -p {$p} {$h} 2>/dev/null | ssh-keygen -lf - -E md5 2>/dev/null | head -1 | awk '{print \$2}' | sed 's/^MD5://')
        [ -n "\$fp" ] || { echo "error=couldn't reach {$host} on port {$port}, or it has no ed25519 host key: is the address right, and does it accept connections from this server?"; exit 1; }
        echo "fingerprint=\$fp"
        SH;
    }
}
