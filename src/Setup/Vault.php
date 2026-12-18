<?php

namespace PaulBonnette\ServerKit\Setup;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * An sftp-backup server (a backup vault): what setup puts on it. Other servers push backups to it over SFTP, each
 * with its own key that may only add files into its own folder (no listing, reading, deleting or renaming), on a
 * separate port that only those servers can reach. resources/vault.py, run by systemd timers as root, checks each upload,
 * moves it into a store the sources can't see, rotates old backups, restores the newest of each source to check it,
 * and sends a phone message (ntfy) when a source goes quiet. Ops asks it what it has: `composer server vault`.
 */
final class Vault
{
    public const SCRIPT = '/usr/local/sbin/server-kit-vault';

    public const CONF = '/etc/server-kit/vault.conf';

    public const ROOT = '/srv/vault';

    public const PORT = 2222;

    public const SSHD_FILE = '/etc/ssh/sshd_config.d/90-server-kit-vault.conf';

    /** The jobs: name => [what it runs, when]. Each is a systemd service and timer, server-kit-vault-NAME. */
    public const JOBS = [
        'ingest' => ['ingest', ['OnBootSec=2min', 'OnUnitActiveSec=60s', 'AccuracySec=10s']],
        'rotate' => ['rotate', ['OnCalendar=*-*-* 04:30:00', 'Persistent=true']],
        'alert' => ['alert', ['OnCalendar=hourly', 'Persistent=true']],
        'restore' => ['restore --due', ['OnCalendar=*-*-* 05:30:00', 'Persistent=true']],
    ];

    /** @return array{daily: int, weekly: int, monthly: int, yearly: int} */
    public static function retention(Server $server): array
    {
        $set = (array) $server->setting('vault.retention', []);

        return [
            'daily' => max(0, (int) ($set['daily'] ?? 7)),
            'weekly' => max(0, (int) ($set['weekly'] ?? 4)),
            'monthly' => max(0, (int) ($set['monthly'] ?? 12)),
            'yearly' => max(0, (int) ($set['yearly'] ?? 5)),
        ];
    }

    /** What vault.py reads from /etc/server-kit/vault.conf. */
    public static function conf(Server $server): string
    {
        $conf = [
            'name' => $server->name,
            'retention' => self::retention($server),
            'quota_mb' => max(0, (int) $server->setting('vault.quota_mb', 5000)),
            'max_age_hours' => max(1, (int) $server->setting('vault.max_age_hours', 26)),
            'restore_days' => max(1, \PaulBonnette\ServerKit\Offsite::restoreDays($server) ?: 30),
        ];
        if (($topic = (string) $server->setting('notify.topic', '')) !== '') {
            $conf['ntfy'] = ['url' => rtrim((string) $server->setting('notify.url', 'https://ntfy.sh'), '/'), 'topic' => $topic];
        }

        return json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    /** sshd: SFTP only, on its own port, for the backup users; none of them on the admin port. */
    public static function sshd(): string
    {
        $port = self::PORT;
        $root = self::ROOT;

        return <<<CONF
        # Written by server-kit (setup of an sftp-backup server): changes here are replaced.
        # Port 22 is for the admin (the firewall lets only your computers in); {$port} is for the servers that push backups.
        Port 22
        Port {$port}
        Match LocalPort 22
            DenyGroups backupclients
        Match LocalPort {$port}
            AllowGroups backupclients
            PasswordAuthentication no
            KbdInteractiveAuthentication no
            AuthenticationMethods publickey
            AuthorizedKeysFile {$root}/keys/%u
            ChrootDirectory {$root}/clients/%u
            # Add files and make folders; no removing, renaming or linking. (Listing and reading are closed by the folder's mode.)
            ForceCommand internal-sftp -P remove,rmdir,rename,posix-rename,symlink,link -d /upload
            AllowTcpForwarding no
            AllowAgentForwarding no
            X11Forwarding no
            PermitTTY no
            PermitTunnel no
        Match All

        CONF;
    }

    /** @return array<string, string> file name => its text */
    public static function units(): array
    {
        $script = self::SCRIPT;
        $files = [];
        foreach (self::JOBS as $name => [$run, $when]) {
            $sandbox = $name === 'restore'
                ? ['PrivateNetwork=yes', 'ProtectSystem=strict', 'ProtectHome=yes', 'ReadWritePaths='.self::ROOT.'/ledger', 'MemoryMax=2G', 'TimeoutStartSec=2h']
                : ['TimeoutStartSec=1h'];
            $files["server-kit-vault-{$name}.service"] = implode("\n", [
                '[Unit]', "Description=Backup vault: {$name} (server-kit)", '',
                '[Service]', 'Type=oneshot', "ExecStart={$script} {$run}", 'PrivateTmp=yes', 'NoNewPrivileges=yes', ...$sandbox,
            ])."\n";
            $files["server-kit-vault-{$name}.timer"] = implode("\n", [
                '[Unit]', "Description=Backup vault: {$name} (server-kit)", '',
                '[Timer]', ...$when, '',
                '[Install]', 'WantedBy=timers.target',
            ])."\n";
        }

        return $files;
    }

    /** What setup lists for the app section. @return list<string> */
    public static function summary(Server $server): array
    {
        $r = self::retention($server);

        return [
            'SFTP for the servers that push backups here, on port '.self::PORT.' (each with its own key: add files only, no listing, reading, deleting or renaming)',
            'an ingest job every minute: each upload is checked, then moved where the source cannot reach it',
            "rotation at 04:30: the newest of the last {$r['daily']} days, {$r['weekly']} weeks, {$r['monthly']} months and {$r['yearly']} years are kept",
            'a restore check of each source\'s newest backup every '.max(1, \PaulBonnette\ServerKit\Offsite::restoreDays($server) ?: 30).' days, and a phone message when a source goes quiet',
        ];
    }

    /** Safe to run again: it installs what is missing and brings the files up to date. */
    public static function install(Server $server): string
    {
        $script = base64_encode((string) file_get_contents(__DIR__.'/../../resources/vault.py'));
        $conf = base64_encode(self::conf($server));
        $sshd = base64_encode(self::sshd());
        $path = self::SCRIPT;
        $confFile = self::CONF;
        $sshdFile = self::SSHD_FILE;
        $root = self::ROOT;
        $port = self::PORT;

        $sh = <<<SH
        set -e
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        put() { base64 -d | asroot tee "\$1" >/dev/null; }
        if ! command -v python3 >/dev/null; then
          asroot env DEBIAN_FRONTEND=noninteractive apt-get install -y -q python3 >/dev/null
          echo "step=python3 installed"
        fi
        asroot groupadd -f backupclients
        asroot install -d -m 755 /etc/server-kit "{$root}" "{$root}/clients" "{$root}/keys"
        asroot install -d -m 700 "{$root}/store" "{$root}/ledger" "{$root}/rejected"
        echo "step=folders under {$root}: clients, keys, store (root only), ledger, rejected"
        printf '%s' '{$script}' | put {$path}; asroot chmod 755 {$path}
        printf '%s' '{$conf}' | put {$confFile}; asroot chmod 600 {$confFile}
        echo "step=the vault script and its settings (retention, quota, how long a source may be silent)"

        SH;

        foreach (self::units() as $file => $text) {
            $sh .= "printf '%s' '".base64_encode($text)."' | put /etc/systemd/system/{$file}\n";
        }
        $timers = implode(' ', array_map(fn ($n) => "server-kit-vault-{$n}.timer", array_keys(self::JOBS)));
        $sh .= <<<SH
        asroot systemctl daemon-reload
        asroot systemctl enable --now {$timers} >/dev/null 2>&1
        echo "step=jobs scheduled: ingest, rotate, alert, restore check (systemd timers)"

        # SFTP on its own port. Ubuntu starts sshd from ssh.socket, which ignores Port: use the service.
        asroot install -d -m 755 /etc/ssh/sshd_config.d
        printf '%s' '{$sshd}' | put {$sshdFile}
        if ! asroot sshd -t 2>/tmp/server-kit-sshd.err; then
          asroot rm -f {$sshdFile}
          echo "error=sshd did not accept the vault settings, so they were taken out again: \$(head -c 300 /tmp/server-kit-sshd.err)"
          exit 1
        fi
        if systemctl is-enabled ssh.socket >/dev/null 2>&1 || systemctl is-active ssh.socket >/dev/null 2>&1; then
          asroot systemctl disable --now ssh.socket >/dev/null 2>&1 || true
          asroot systemctl enable ssh.service >/dev/null 2>&1 || true
        fi
        asroot systemctl restart ssh >/dev/null 2>&1 || asroot systemctl restart sshd
        for i in 1 2 3 4 5; do ss -ltn 2>/dev/null | grep -q ':{$port} ' && break; sleep 1; done
        ss -ltn 2>/dev/null | grep -q ':{$port} ' || { echo "error=nothing is listening on port {$port}: sudo journalctl -u ssh -n 30"; exit 1; }
        echo "step=SFTP for sources on port {$port}; admin SSH stays on 22"
        SH;

        return $sh;
    }

    /** Ops asks what the vault holds. */
    public static function status(?string $source = null): string
    {
        return 'asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }'."\n"
            .'asroot '.escapeshellarg(self::SCRIPT).' status'.($source !== null ? ' '.escapeshellarg($source) : '');
    }

    /** Let a source in: its public key, and the address it pushes from. */
    public static function addClient(string $source, string $key, ?string $address): string
    {
        return 'asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }'."\n"
            .'asroot '.escapeshellarg(self::SCRIPT).' add-client '.escapeshellarg($source).' '.escapeshellarg($key)
            .($address !== null ? ' --from '.escapeshellarg($address) : '');
    }

    public static function removeClient(string $source): string
    {
        return 'asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }'."\n"
            .'asroot '.escapeshellarg(self::SCRIPT).' remove-client '.escapeshellarg($source);
    }

    public static function restore(?string $source): string
    {
        return 'asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }'."\n"
            .'asroot '.escapeshellarg(self::SCRIPT).' restore'.($source !== null ? ' '.escapeshellarg($source) : '');
    }
}
