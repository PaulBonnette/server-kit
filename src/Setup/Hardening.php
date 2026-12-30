<?php

namespace PaulBonnette\ServerKit\Setup;

/**
 * Small settings from the CIS list for Ubuntu that a web server can have without anyone noticing: part of setup's base,
 * checked by health (`hardening`). What would get in the way (a sudo password, no SSH tunnels, partitions) isn't here.
 * Every part stands alone: one that can't be set says so and setup goes on.
 */
final class Hardening
{
    public const SSH_FILE = '/etc/ssh/sshd_config.d/01-server-kit-hardening.conf';

    public const SYSCTL_FILE = '/etc/sysctl.d/90-server-kit.conf';

    /** The firewall's own kernel settings: it sets them every time it starts, after everyone else's. */
    public const UFW_FILE = '/etc/ufw/sysctl.conf';

    public const MODULES_FILE = '/etc/modprobe.d/server-kit.conf';

    /** Seconds to log in. */
    public const LOGIN_TIME = 60;

    /** A connection that doesn't answer is asked again after this many seconds, and closed when it misses two. */
    public const ALIVE = 60;

    /** Checksums with SHA-1 or only 64 bits. OpenSSH has had better ones since 2013. */
    public const OLD_MACS = ['hmac-sha1', 'hmac-sha1-etm@openssh.com', 'umac-64@openssh.com', 'umac-64-etm@openssh.com'];

    /** File systems and network protocols a server has no use for, and that any program could make the kernel load. */
    public const MODULES = ['cramfs', 'freevxfs', 'hfs', 'hfsplus', 'jffs2', 'dccp', 'tipc', 'rds', 'sctp'];

    /** Disks one plugs in: no use on a virtual server. Not blocked on a real machine, which may start from one (a Pi). */
    public const PLUGGED = ['usb-storage', 'uas', 'firewire-core', 'firewire-ohci'];

    public const CRON = ['/etc/crontab', '/etc/cron.d', '/etc/cron.hourly', '/etc/cron.daily', '/etc/cron.weekly', '/etc/cron.monthly', '/etc/cron.yearly'];

    /** The memory programs share is a folder where everyone may write: nobody may start a program from it. */
    public const SHM = 'tmpfs /dev/shm tmpfs defaults,nosuid,nodev,noexec 0 0';

    /** Prints how /dev/shm is mounted (rw,nosuid,nodev,...), or nothing when it isn't a mount of its own. */
    private const SHM_NOW = "awk '\$2 == \"/dev/shm\" {o = \$4} END {print o}' /proc/self/mounts";

    /** Where a crash dump goes: to a program that throws it away. */
    public const NO_DUMPS = '|/bin/false';

    /**
     * What the kernel protects programs and the network with, under /proc/sys; a * is every network card.
     * [min or max, the loosest value that is all right, what setup writes, group, what is wrong otherwise].
     * Most are Ubuntu's own defaults. Not here, because servers do need them: passing traffic on (Docker, VPNs), and
     * programs making sandboxes of their own (Chrome).
     */
    public const KERNEL = [
        'kernel/randomize_va_space' => ['min', 2, 2, 'kernel', 'programs are always at the same place in memory'],
        'kernel/kptr_restrict' => ['min', 2, 2, 'kernel', 'programs can see addresses of the kernel'],
        'kernel/dmesg_restrict' => ['min', 1, 1, 'kernel', "every program can read the kernel's messages"],
        'kernel/yama/ptrace_scope' => ['min', 1, 1, 'kernel', "a program can read another one's memory"],
        'kernel/unprivileged_bpf_disabled' => ['min', 1, 2, 'kernel', 'every program can load small programs into the kernel (BPF)'],
        'net/core/bpf_jit_harden' => ['min', 2, 2, 'kernel', "small programs in the kernel (BPF) aren't protected against abuse"],
        'fs/protected_symlinks' => ['min', 1, 1, 'kernel', "links in shared folders aren't protected"],
        'fs/protected_hardlinks' => ['min', 1, 1, 'kernel', "links to others' files aren't protected"],
        'fs/protected_fifos' => ['min', 1, 1, 'kernel', "pipes in shared folders aren't protected"],
        'fs/protected_regular' => ['min', 1, 2, 'kernel', "files in shared folders aren't protected"],
        'net/ipv4/tcp_syncookies' => ['min', 1, 1, 'network', 'a flood of half-open connections can lock visitors out'],
        'net/ipv4/conf/*/rp_filter' => ['min', 1, 2, 'network', "it doesn't check where traffic comes from"],
        'net/ipv4/conf/*/log_martians' => ['min', 1, 1, 'network', "traffic from impossible addresses isn't logged"],
        'net/ipv4/conf/*/accept_source_route' => ['max', 0, 0, 'network', 'a sender may choose the route'],
        'net/ipv6/conf/*/accept_source_route' => ['max', 0, 0, 'network', 'a sender may choose the IPv6 route'],
        'net/ipv4/conf/*/accept_redirects' => ['max', 0, 0, 'network', 'it takes routes from others'],
        'net/ipv6/conf/*/accept_redirects' => ['max', 0, 0, 'network', 'it takes IPv6 routes from others'],
    ];

    /**
     * loosest PATH min|max: the loosest value in force, or nothing when this kernel doesn't have it. The server's own card (lo)
     * doesn't count. For rp_filter and log_martians the higher one of "all" and the card's own counts; a new card gets the
     * default. Some can only be read as root.
     */
    private const LOOSEST = <<<'SH'
        loosest() {
          for f in /proc/sys/$1; do
            case "$f" in */conf/lo/*) continue;; */conf/all/rp_filter|*/conf/all/log_martians) a=$(cat "$f"); if [ "$a" -gt 0 ]; then echo "all $a"; else continue; fi;; esac
            v=$(cat "$f" 2>/dev/null || { [ -e "$f" ] && asroot cat "$f" 2>/dev/null; }) && echo "one $v"
          done | sort -n -k2 | awk -v w="$2" '$1 == "all" {all = $2} NR == 1 {low = $2} {high = $2} END {if (NR) print all != "" ? all : (w == "min" ? low : high)}'
        }
        SH;

    public static function sshSettings(): string
    {
        return "# Written by server-kit (setup): changes here are replaced.\nX11Forwarding no\nAllowAgentForwarding no\nLoginGraceTime ".self::LOGIN_TIME."\nClientAliveInterval ".self::ALIVE."\nClientAliveCountMax 2\nMACs -".implode(',', self::OLD_MACS)."\n";
    }

    public static function sysctlSettings(): string
    {
        return "# Written by server-kit (setup): changes here are replaced.\n"
            ."# Only a router tells others about routes, or needs to be told. The * is for the cards that are there already.\n"
            ."net.ipv4.conf.all.send_redirects = 0\nnet.ipv4.conf.default.send_redirects = 0\n-net.ipv4.conf.*.send_redirects = 0\n"
            ."net.ipv4.conf.all.secure_redirects = 0\nnet.ipv4.conf.default.secure_redirects = 0\n-net.ipv4.conf.*.secure_redirects = 0\n"
            ."# No crash dumps: what a program had in memory (passwords, keys) would be in a file.\n"
            .'kernel.core_pattern = '.self::NO_DUMPS."\nfs.suid_dumpable = 0\n";
    }

    /** Prints ssh_changed=yes when SSH got new settings: a new login is tried then, and undoSsh() takes them back. */
    public static function apply(): string
    {
        [$sshFile, $sysctlFile, $modulesFile, $ufwFile] = [self::SSH_FILE, self::SYSCTL_FILE, self::MODULES_FILE, self::UFW_FILE];
        $ssh = escapeshellarg(self::sshSettings());
        $sysctl = escapeshellarg(self::sysctlSettings());
        [$modules, $plugged] = [implode(' ', self::MODULES), implode(' ', self::PLUGGED)];
        $cron = implode(' ', self::CRON);
        $loosest = self::LOOSEST;
        [$shm, $shmNow] = [self::SHM, self::SHM_NOW];
        $kernel = '';
        foreach (self::KERNEL as $path => [$worst, $limit, $value]) {
            $kernel .= "want '{$path}' {$worst} {$limit} {$value}\n";
        }

        return <<<SH
        set -e
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        # put FILE TEXT: true when the file wasn't like that yet.
        put() {
          if printf '%s' "\$2" | asroot cmp -s - "\$1"; then return 1; fi
          asroot mkdir -p "\$(dirname "\$1")"; printf '%s' "\$2" | asroot tee "\$1" >/dev/null; asroot chmod 644 "\$1"
        }

        if ! asroot grep -qiE '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config\\.d/\\*\\.conf' /etc/ssh/sshd_config; then
          echo "step=! SSH hardening left out: /etc/ssh/sshd_config does not read sshd_config.d/*.conf"
        elif put {$sshFile} {$ssh}; then
          if out=\$(asroot sshd -t 2>&1); then
            asroot systemctl reload ssh 2>/dev/null || asroot systemctl reload sshd 2>/dev/null || asroot systemctl restart ssh 2>/dev/null || asroot service ssh reload
            echo "ssh_changed=yes"
          else
            asroot rm -f {$sshFile}
            echo "step=! SSH hardening left out, sshd rejected it: \$out"
          fi
        fi

        # apport (Ubuntu's crash reports) switches dumps on when it starts.
        if systemctl is-enabled -q apport 2>/dev/null; then asroot systemctl disable --now apport >/dev/null 2>&1 || true; fi
        {$loosest}
        settings={$sysctl}
        # want PATH min|max LIMIT VALUE: a setting goes in the file when it is too loose now, and stays there. One that is
        # all right, or stricter, is left to whoever made it.
        want() {
          name=\$(printf %s "\$1" | tr / .); had=no; bad=no
          if asroot grep -qxF -e "\$name = \$4" -e "-\$name = \$4" {$sysctlFile} 2>/dev/null; then had=yes; fi
          v=\$(loosest "\$1" "\$2")
          if [ -n "\$v" ]; then
            if [ "\$2" = min ] && [ "\$v" -lt "\$3" ]; then bad=yes; fi
            if [ "\$2" = max ] && [ "\$v" -gt "\$3" ]; then bad=yes; fi
          fi
          if [ \$had = no ] && [ \$bad = no ]; then return 0; fi
          case "\$name" in
            *'*'*) settings="\$settings\$(printf '%s' "\$name" | sed 's/[*]/all/') = \$4
        \$(printf '%s' "\$name" | sed 's/[*]/default/') = \$4
        -\$name = \$4
        ";;
            *) settings="\$settings\$name = \$4
        ";;
          esac
          # A file that is read after ours has the last word at every start.
          for f in /etc/sysctl.d/*.conf; do
            if [ \$bad = yes ] && [ "\${f##*/}" \> "90-server-kit.conf" ] && grep -qE "^[[:space:]]*-?\$(printf '%s' "\$name" | sed 's/[.]/[.\/]/g; s/[*]/[^.\/]+/')[[:space:]]*=" "\$f" 2>/dev/null; then
              echo "step=! \$f sets \$name too, and is read later: take it out there, or it is back at the next start"
            fi
          done
        }
        {$kernel}
        put {$sysctlFile} "\$settings" || true
        # Ubuntu's firewall switches the log for impossible addresses off when it starts: only that is changed in its file.
        if asroot test -f {$ufwFile}; then
          asroot sed -i -E 's#^([[:space:]]*net[./]ipv4[./]conf[./][^./[:space:]=]+[./]log_martians[[:space:]]*=[[:space:]]*)0[[:space:]]*\$#\\11#' {$ufwFile}
        fi
        if ! asroot /usr/lib/systemd/systemd-sysctl {$sysctlFile} >/dev/null 2>&1 && ! asroot sysctl -q -e -p {$sysctlFile} >/dev/null 2>&1; then
          echo "step=! some network or crash dump settings couldn't be set now: they are read at the next start"
        fi

        text="# Written by server-kit (setup): changes here are replaced."
        modules='{$modules}'
        if systemd-detect-virt -q --vm 2>/dev/null; then modules="\$modules {$plugged}"; fi
        for m in \$modules; do
          if [ "\$(awk -v m="\$(printf %s "\$m" | tr - _)" '\$1 == m {print \$3}' /proc/modules 2>/dev/null)" -gt 0 ] 2>/dev/null; then echo "step=! kernel module \$m is in use: not blocked"; continue; fi
          text="\$text
        install \$m /bin/false
        blacklist \$m"
        done
        put {$modulesFile} "\$text
        " || true

        for f in {$cron}; do if [ -e "\$f" ]; then asroot chmod go-rwx "\$f"; fi; done
        asroot chmod go-rwx /etc/ssh/sshd_config

        # Now with a remount, at the next start with a line in fstab. That file decides whether the server starts, so the new
        # one is checked first and put in place in one move; a line that is there already is its owner's.
        line=\$(awk '\$1 !~ /^#/ && (\$2 == "/dev/shm" || \$2 == "/run/shm")' /etc/fstab 2>/dev/null || true)
        shm=\$({$shmNow})
        if [ -n "\$line" ] && ! printf '%s' "\$line" | grep -qw noexec; then
          echo "step=! programs can be started from shared memory: /etc/fstab has a line of its own for it, so add noexec to its options there and restart"
        elif [ -n "\$shm" ]; then
          case ",\$shm," in *,noexec,*) on=yes;; *) on=no; if asroot mount -o remount,bind,nosuid,nodev,noexec /dev/shm 2>/dev/null; then on=yes; fi;; esac
          if [ \$on = no ]; then
            echo "step=! programs can be started from shared memory: this server doesn't let /dev/shm be changed (a container?)"
          elif [ -z "\$line" ] && [ -f /etc/fstab ] && [ ! -L /etc/fstab ]; then
            new=/etc/fstab.server-kit
            asroot cp -p /etc/fstab \$new
            if [ -n "\$(tail -c 1 /etc/fstab)" ]; then echo | asroot tee -a \$new >/dev/null; fi
            printf '%s\\n' '# Written by server-kit (setup): no programs from shared memory.' '{$shm}' | asroot tee -a \$new >/dev/null
            if asroot findmnt --verify --tab-file \$new >/dev/null 2>&1; then
              asroot mv \$new /etc/fstab
              asroot systemctl daemon-reload 2>/dev/null || true
            else
              asroot rm -f \$new
              echo "step=! no programs from shared memory only until the next restart: /etc/fstab was left as it is, because it wouldn't pass its check. See: sudo findmnt --verify"
            fi
          fi
        fi
        echo "step=hardened: SSH, network, kernel, crash dumps off, unused kernel modules, cron files, shared memory"
        SH;
    }

    public static function undoSsh(): string
    {
        $file = self::SSH_FILE;

        return <<<SH
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        asroot rm -f {$file}
        asroot systemctl reload ssh 2>/dev/null || asroot systemctl reload sshd 2>/dev/null || asroot systemctl restart ssh 2>/dev/null || asroot service ssh reload
        SH;
    }

    /** What is in force now, for the health check (asroot is there already). */
    public static function read(): string
    {
        [$modules, $plugged] = [implode(' ', self::MODULES), implode(' ', self::PLUGGED)];
        $cron = implode(' ', self::CRON);
        $loosest = self::LOOSEST;
        [$shmNow, $ufwFile] = [self::SHM_NOW, self::UFW_FILE];
        $kernel = '';
        foreach (self::KERNEL as $path => [$worst]) {
            $kernel .= "echo \"{$path}=\$(loosest '{$path}' {$worst})\"\n";
        }

        return <<<SH
        {$loosest}
        {$kernel}
        asroot sshd -T 2>&1 | grep -iE '^(x11forwarding|allowagentforwarding|logingracetime|clientaliveinterval|clientalivecountmax|macs) |sudo:' | sed 's/^\\([a-z0-9]*\\) /\\1=/'
        for k in send_redirects secure_redirects; do echo "\$k=\$(cat /proc/sys/net/ipv4/conf/*/\$k 2>/dev/null | sort -rn | head -1)"; done
        echo "core=\$(cat /proc/sys/kernel/core_pattern 2>/dev/null)"
        echo "suid_dumpable=\$(cat /proc/sys/fs/suid_dumpable 2>/dev/null)"
        # It would load what a module needs first (insmod ...), also when the module itself is blocked (install /bin/false).
        modules='{$modules}'; if systemd-detect-virt -q --vm 2>/dev/null; then modules="\$modules {$plugged}"; fi
        for m in \$modules; do w=\$(asroot modprobe -n -v "\$m" 2>/dev/null || true); case "\$w" in *'install /bin/false'*) ;; *insmod*) echo "module=\$m";; esac; done
        for f in {$cron}; do [ -e "\$f" ] && [ -n "\$(find "\$f" -maxdepth 0 -perm /077 2>/dev/null)" ] && echo "cron=\$f"; done
        [ -n "\$(find /etc/ssh/sshd_config -maxdepth 0 -perm /077 2>/dev/null)" ] && echo "sshd_config=open"
        echo "shm=\$({$shmNow})"
        asroot grep -qsE '^[[:space:]]*net[./]ipv4[./]conf[./]all[./]log_martians[[:space:]]*=[[:space:]]*0' {$ufwFile} && echo "ufw_martians=off"
        true
        SH;
    }
}
