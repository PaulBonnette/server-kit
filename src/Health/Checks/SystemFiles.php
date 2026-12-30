<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Files that decide who is root. A program with extra rights (setuid, setgid) that no package brought is how someone
 * who broke in comes back as root; the rest are mistakes: passwords others can read, settings others can change, files
 * for everyone, files of nobody. It looks at every disk of the server, and keeps no list of what it found before.
 */
class SystemFiles extends Check
{
    /** Seconds the search may take. */
    private const PATIENCE = 40;

    /** What Ubuntu's and Debian's packages give extra rights. Another program of theirs, such as bash, got them from someone. */
    private const KNOWN = [
        'at', 'authopen', 'bsd-write', 'bwrap', 'chage', 'chfn', 'chrome-sandbox', 'chsh', 'crontab', 'dbus-daemon-launch-helper', 'dotlockfile', 'dotlock.mailutils',
        'exim4', 'expiry', 'fping', 'fping6', 'fusermount', 'fusermount3', 'gpasswd', 'lockfile', 'lxc-user-nic', 'maidag', 'mail-lock', 'mail-touchlock', 'mail-unlock',
        'mlocate', 'mount', 'mount.cifs', 'mount.ecryptfs_private', 'mount.nfs', 'mtr-packet', 'newgidmap', 'newgrp', 'newuidmap', 'ntfs-3g', 'pam_extrausers_chkpwd',
        'passwd', 'ping', 'ping6', 'pkexec', 'plocate', 'polkit-agent-helper-1', 'postdrop', 'postlog', 'postqueue', 'pppd', 'procmail', 'screen', 'snap-confine',
        'ssh-agent', 'ssh-keysign', 'su', 'sudo', 'sudo.ws', 'traceroute6.iputils', 'umount', 'unix_chkpwd', 'utempter', 'vmware-user-suid-wrapper', 'wall', 'write',
        'write.ul', 'Xorg.wrap',
    ];

    public function name(): string
    {
        return 'system-files';
    }

    public function category(): string
    {
        return 'security';
    }

    public function advice(Server $server): ?string
    {
        return "See: composer server run --server={$server->name} -- 'df -hT; df -i'";
    }

    public function slow(): bool
    {
        return true;
    }

    public function command(Server $server): ?string
    {
        // Container images have programs with extra rights of their own, in folders only root can enter.
        $patience = self::PATIENCE;

        return "patience={$patience}\n".<<<'SH'
        asroot env patience="$patience" bash -s <<'ROOT'
        echo "read=yes"
        look() { for f in "${@:2}"; do [ -e "$f" ] && stat -L -c "file=$1 %a %U %G %n" "$f"; done; }
        look settings /etc/passwd /etc/passwd- /etc/group /etc/group- /etc/sudoers /etc/sudoers.d /etc/sudoers.d/* /etc/ssh /etc/ssh/sshd_config /etc/ssh/sshd_config.d /etc/ssh/sshd_config.d/*
        look secret /etc/shadow /etc/shadow- /etc/gshadow /etc/gshadow-
        look key /etc/ssh/ssh_host_*_key
        while IFS=: read -r u _ _ _ _ home _; do
          [ -e "$home/.ssh/authorized_keys" ] && look "login:$u" "$home" "$home/.ssh" "$home/.ssh/authorized_keys"
        done < /etc/passwd
        places=$( { echo /; findmnt -rno TARGET -t ext2,ext3,ext4,xfs,btrfs,f2fs; } 2>/dev/null | sort -u)
        found=$(timeout "$patience" find $places -xdev \( -path /var/lib/docker -o -path /var/lib/containerd -o -path /var/lib/containers -o -path /var/lib/lxc -o -path /var/lib/lxd -o -path /var/snap/lxd \) -prune -o \( \
          \( -type f -perm /6000 -printf 'extra=%m %u %g %p\n' \) , \
          \( -type f -perm -0002 -printf 'open=%p\n' \) , \
          \( -type d -perm -0002 ! -perm -1000 -printf 'open=%p\n' \) , \
          \( \( -nouser -o -nogroup \) -printf 'nobody=%p\n' \) \) 2>/dev/null)
        [ $? = 124 ] && echo "slow=yes"
        found=$(printf '%s\n' "$found" | sort -u)
        for kind in open nobody; do
          printf '%s\n' "$found" | grep "^$kind=" | head -20
          echo "count-$kind=$(printf '%s\n' "$found" | grep -c "^$kind=")"
        done
        printf '%s\n' "$found" | grep '^extra='
        programs=$(printf '%s\n' "$found" | sed -n 's/^extra=[0-7]* [^ ]* [^ ]* //p')
        if [ -n "$programs" ]; then
          printf '%s\n' "$programs" | tr '\n' '\0' | xargs -0 md5sum 2>/dev/null | sed 's/^/is=/'
          # What the packages say they installed; /usr/bin/su can be in the list as bin/su.
          known=$(awk 'FNR == NR {p = substr($0, 2); want[p] = $0; sub(/^usr\//, "", p); want[p] = $0; next}
            {f = $0; sub(/^[^ ]+ +/, "", f); if (f in want) {n = FILENAME; sub(/.*\//, "", n); sub(/(:[^:]*)?\.md5sums$/, "", n); print "package=" $1 " " n " " want[f]}}' \
            <(printf '%s\n' "$programs") /var/lib/dpkg/info/*.md5sums 2>/dev/null)
          printf '%s\n' "$known"
          printf '%s\n' "$programs" | while read -r f; do   # a package without checksums
            case "$known"$'\n' in *" $f"$'\n'*) continue;; esac
            { n=$(dpkg -S "$f" 2>/dev/null || dpkg -S "${f#/usr}" 2>/dev/null) && echo "package=- ${n%%[:,]*} $f"; } || true
          done
        fi
        ROOT
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }
        $lines = [];
        foreach ($output->lines() as $line) {
            if (preg_match('/^([a-z-]+)=(.*)$/', $line, $m) === 1) {
                $lines[$m[1]][] = (string) preg_replace('/[\x00-\x1f\x7f]/', '?', $m[2]);   // a file's name can hold anything
            }
        }
        if (! isset($lines['read'], $lines['file'], $lines['extra'])) {   // every server has sudo or su, so none found is not read
            return Result::warn('could not read the files', array_slice($output->lines(), 0, 3));
        }

        [$programs, $results] = $this->programs($server, $lines);
        $results = [...$results, ...$this->permissions($server, $lines['file'])];
        $run = "composer server run --server={$server->name} -- ";
        foreach ([
            'open' => ['everyone on the server may change', 'chmod o-w', ''],
            'nobody' => ['no user on the server owns', 'chown root:root', '  (or give it to the user it is for)'],
        ] as $kind => [$what, $command, $comment]) {
            $paths = $lines[$kind] ?? [];
            $count = (int) ($lines["count-{$kind}"][0] ?? 0);
            if ($count > 0 && $paths !== []) {
                $results[] = Result::warn($count === 1 ? "{$paths[0]}: {$what} it" : "{$paths[0]} and ".($count - 1)." more: {$what} them", $count === 1 ? [] : $paths)
                    ->withHint("Run: {$run}sudo {$command} ".implode(' ', array_map(self::path(...), array_slice($paths, 0, 5))).$comment);
            }
        }
        if (isset($lines['slow'])) {
            $results[] = Result::warn('not every file was looked at: the search took over '.self::PATIENCE.' s')->withHint((string) $this->advice($server));
        }

        return Result::worst($results, "private files are private, {$programs} programs with extra rights all from packages");
    }

    /**
     * @param  array<string, list<string>>  $lines
     * @return array{0: int, 1: list<Result>} how many programs have extra rights, and what is wrong with them
     */
    private function programs(Server $server, array $lines): array
    {
        $sums = $packages = [];
        foreach ($lines['is'] ?? [] as $line) {
            if (preg_match('/^\\\\?([0-9a-f]{32}) [ *](.+)$/', $line, $m) === 1) {
                $sums[$m[2]] = $m[1];
            }
        }
        foreach ($lines['package'] ?? [] as $line) {
            [$sum, $package, $path] = explode(' ', $line, 3) + [1 => '', ''];
            $packages[$path][$package] = $sum;
        }
        $mine = array_map(strval(...), (array) $server->setting('security.root_programs', []));
        $run = "composer server run --server={$server->name} -- ";

        $results = [];
        foreach ($lines['extra'] as $line) {
            [$mode, $user, $group, $path] = explode(' ', $line, 4) + [1 => '', '', ''];
            if (in_array($path, $mine, true)) {
                continue;
            }
            $as = ((int) octdec($mode) & 04000) !== 0 ? "runs as {$user} for everyone" : "runs with the rights of the group {$group} for everyone";
            $from = $packages[$path] ?? [];
            $file = self::path($path);
            if ($from !== [] && ! in_array('-', $from, true) && ! in_array($sums[$path] ?? '', $from, true)) {
                $package = (string) array_key_first($from);
                $results[] = Result::fail("{$path} {$as} and is not what the package {$package} installed")
                    ->withHint("See when it changed: {$run}sudo ls -lc {$file}\nRun: {$run}sudo apt-get install --reinstall -y {$package}  (not your change? Someone may have broken in)");
            } elseif ($from === [] || ! in_array(basename($path), self::KNOWN, true)) {
                $results[] = Result::fail("{$path} {$as}".($from === [] ? ' and is from no package' : ', which its package is not known to ask for'))
                    ->withHint("See when it came: {$run}sudo ls -lc {$file}\nRun: {$run}sudo chmod ug-s {$file}  (yours? Add it to security.root_programs instead)");
            }
        }

        return [count($lines['extra']), $results];
    }

    /**
     * @param  list<string>  $files  "kind mode user group path"
     * @return list<Result>
     */
    private function permissions(Server $server, array $files): array
    {
        $results = [];
        foreach ($files as $line) {
            [$kind, $mode, $user, $group, $path] = explode(' ', $line, 5) + [1 => '0', '', '', ''];
            $mode = (int) octdec($mode);
            $owner = str_starts_with($kind, 'login:') ? substr($kind, 6) : 'root';
            // A group of the owner's own is the owner.
            $change = ($mode & 0002) !== 0 || (($mode & 0020) !== 0 && ! in_array($group, ['root', $owner], true)) || ! in_array($user, ['root', $owner], true);
            $read = match ($kind) {
                'secret' => ($mode & 0004) !== 0 || (($mode & 0040) !== 0 && ! in_array($group, ['root', 'shadow'], true)),
                'key' => ($mode & 0004) !== 0 || (($mode & 0040) !== 0 && ! in_array($group, ['root', 'ssh_keys'], true)),
                default => false,
            };
            if (! $change && ! $read) {
                continue;
            }
            $right = match ($kind) {
                'secret' => 'chown root:shadow '.self::path($path).' && sudo chmod 640',
                'key' => 'chown root:root '.self::path($path).' && sudo chmod 600',
                default => "chown {$owner} ".self::path($path).' && sudo chmod go-w',
            };
            $what = match ($kind) {
                'secret' => 'password hashes',
                'key' => "the server's SSH key",
                'settings' => 'who may log in and become root',
                default => "the keys that log in as {$owner}",
            };
            $results[] = Result::fail("{$path}: others can ".($change ? 'change' : 'read')." {$what}")
                ->withHint("Run: composer server run --server={$server->name} -- ".escapeshellarg("sudo {$right} ".self::path($path)));
        }

        return $results;
    }

    /** As it can be typed after a command. */
    private static function path(string $path): string
    {
        return preg_match('#^[\w./@+:-]+$#', $path) === 1 ? $path : escapeshellarg($path);
    }
}
