<?php

namespace PaulBonnette\ServerKit\Health;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * One look at every disk of the server, for two checks: root-programs and permissions. They send the same command, so it
 * runs once (RemoteScript). Nothing is kept of what it found before.
 */
final class FileSearch
{
    /** Seconds the search may take. Just after a restart nothing is in memory yet, and a small server's disk is slow. */
    private const PATIENCE = 60;

    /** How the result of a search that ran out of time starts. */
    public const UNFINISHED = 'not every file was looked at';

    public static function command(): string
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
        # stdbuf: each line is printed when it is found, so what was found stays when time runs out.
        places=$( { echo /; findmnt -rno TARGET -t ext2,ext3,ext4,xfs,btrfs,f2fs; } 2>/dev/null | sort -u)
        found=$(timeout "$patience" stdbuf -oL find $places -xdev \( -path /var/lib/docker -o -path /var/lib/containerd -o -path /var/lib/containers -o -path /var/lib/lxc -o -path /var/lib/lxd -o -path /var/snap/lxd \) -prune -o \( \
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

    public static function advice(Server $server): string
    {
        return "See: composer server run --server={$server->name} -- 'df -hT; df -i'";
    }

    /**
     * What it printed, by kind; or the result when it couldn't look.
     *
     * @return array<string, list<string>>|Result
     */
    public static function read(Output $output): array|Result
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
        if (isset($lines['slow'])) {
            $lines['extra'] ??= [];   // time ran out before the first one: unfinished() says so
        }
        if (! isset($lines['read'], $lines['file'], $lines['extra'])) {   // every server has sudo or su, so none found is not read
            return Result::warn('could not read the files', array_slice($output->lines(), 0, 3));
        }

        return $lines;
    }

    /**
     * Half a search is not all is well.
     *
     * @param  array<string, list<string>>  $lines
     * @return list<Result>
     */
    public static function unfinished(Server $server, array $lines): array
    {
        return isset($lines['slow'])
            ? [Result::warn(self::UNFINISHED.' in '.self::PATIENCE.' s: just after a restart the disk is slow')
                ->withHint("Try again in a few minutes: composer server health --server={$server->name} --check=permissions,root-programs")] : [];
    }

    /** A path as it can be typed after a command. */
    public static function path(string $path): string
    {
        return preg_match('#^[\w./@+:-]+$#', $path) === 1 ? $path : escapeshellarg($path);
    }
}
