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

    public const MODULES_FILE = '/etc/modprobe.d/server-kit.conf';

    /** Seconds to log in. */
    public const LOGIN_TIME = 60;

    /** Checksums with SHA-1 or only 64 bits. OpenSSH has had better ones since 2013. */
    public const OLD_MACS = ['hmac-sha1', 'hmac-sha1-etm@openssh.com', 'umac-64@openssh.com', 'umac-64-etm@openssh.com'];

    /** File systems and network protocols a server has no use for, and that any program could make the kernel load. */
    public const MODULES = ['cramfs', 'freevxfs', 'hfs', 'hfsplus', 'jffs2', 'dccp', 'tipc', 'rds', 'sctp'];

    public const CRON = ['/etc/crontab', '/etc/cron.d', '/etc/cron.hourly', '/etc/cron.daily', '/etc/cron.weekly', '/etc/cron.monthly', '/etc/cron.yearly'];

    /** Where a crash dump goes: to a program that throws it away. */
    public const NO_DUMPS = '|/bin/false';

    public static function sshSettings(): string
    {
        return "# Written by server-kit (setup): changes here are replaced.\nX11Forwarding no\nLoginGraceTime ".self::LOGIN_TIME."\nMACs -".implode(',', self::OLD_MACS)."\n";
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
        [$sshFile, $sysctlFile, $modulesFile] = [self::SSH_FILE, self::SYSCTL_FILE, self::MODULES_FILE];
        $ssh = escapeshellarg(self::sshSettings());
        $sysctl = escapeshellarg(self::sysctlSettings());
        $modules = implode(' ', self::MODULES);
        $cron = implode(' ', self::CRON);

        return <<<SH
        set -e
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        # put FILE TEXT: true when the file wasn't like that yet.
        put() {
          if printf '%s' "\$2" | asroot cmp -s - "\$1"; then return 1; fi
          asroot mkdir -p "\$(dirname "\$1")"; printf '%s' "\$2" | asroot tee "\$1" >/dev/null; asroot chmod 644 "\$1"
        }

        if ! grep -qiE '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config\\.d/\\*\\.conf' /etc/ssh/sshd_config; then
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
        put {$sysctlFile} {$sysctl} || true
        if ! asroot /usr/lib/systemd/systemd-sysctl {$sysctlFile} >/dev/null 2>&1 && ! asroot sysctl -q -e -p {$sysctlFile} >/dev/null 2>&1; then
          echo "step=! some network or crash dump settings couldn't be set now: they are read at the next start"
        fi

        text="# Written by server-kit (setup): changes here are replaced."
        for m in {$modules}; do
          if [ "\$(awk -v m="\$m" '\$1 == m {print \$3}' /proc/modules 2>/dev/null)" -gt 0 ] 2>/dev/null; then echo "step=! kernel module \$m is in use: not blocked"; continue; fi
          text="\$text
        install \$m /bin/false
        blacklist \$m"
        done
        put {$modulesFile} "\$text
        " || true

        for f in {$cron}; do if [ -e "\$f" ]; then asroot chmod go-rwx "\$f"; fi; done
        echo "step=hardened: SSH, network, crash dumps off, unused kernel modules, cron files"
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
        $modules = implode(' ', self::MODULES);
        $cron = implode(' ', self::CRON);

        return <<<SH
        asroot sshd -T 2>&1 | grep -iE '^(x11forwarding|logingracetime|macs) |sudo:' | sed 's/^\\([a-z0-9]*\\) /\\1=/'
        for k in send_redirects secure_redirects; do echo "\$k=\$(cat /proc/sys/net/ipv4/conf/*/\$k 2>/dev/null | sort -rn | head -1)"; done
        echo "core=\$(cat /proc/sys/kernel/core_pattern 2>/dev/null)"
        echo "suid_dumpable=\$(cat /proc/sys/fs/suid_dumpable 2>/dev/null)"
        # It would load what a module needs first (insmod ...), also when the module itself is blocked (install /bin/false).
        for m in {$modules}; do w=\$(asroot modprobe -n -v "\$m" 2>/dev/null || true); case "\$w" in *'install /bin/false'*) ;; *insmod*) echo "module=\$m";; esac; done
        for f in {$cron}; do [ -e "\$f" ] && [ -n "\$(find "\$f" -maxdepth 0 -perm /077 2>/dev/null)" ] && echo "cron=\$f"; done
        true
        SH;
    }
}
