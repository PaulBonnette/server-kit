<?php

namespace PaulBonnette\ServerKit\Setup;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * A swap file: where memory goes for a moment when it runs out, instead of Linux stopping a program. Part of setup's
 * base, before the updates (they are such a moment), checked by health (`swap`). Swap that is there keeps its size, and
 * whatever can't be done says so and setup goes on.
 */
final class Swap
{
    public const FILE = '/swapfile';

    public const SYSCTL_FILE = '/etc/sysctl.d/91-server-kit-swap.conf';

    /** As much as the memory, between these: more only lets a server that is too small crawl for longer. */
    public const MIN_MB = 1024;

    public const MAX_MB = 2048;

    /** standards.resources.swap: null = by the rule above, false = none, '4G' or '512M' = that much. In MB, 0 for none. */
    public static function wanted(Server $server): ?int
    {
        $set = $server->setting('standards.resources.swap');
        if ($set === null || $set === false) {
            return $set === null ? null : 0;
        }

        return preg_match('/^([1-9]\d{0,5})([MG])B?$/i', is_string($set) ? trim($set) : '', $m) === 1
            ? (int) $m[1] * (strtoupper($m[2]) === 'G' ? 1024 : 1)
            : throw new \InvalidArgumentException("'swap' in config/server-kit.php (standards, resources) is not a size. Write '2G' or '512M', false for none, or null to let setup choose.");
    }

    public static function apply(Server $server): string
    {
        $wanted = self::wanted($server);
        $set = $wanted === null ? '' : (string) $wanted;
        [$file, $sysctl, $min, $max] = [self::FILE, self::SYSCTL_FILE, self::MIN_MB, self::MAX_MB];

        return <<<SH
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        in_fstab() { awk -v f="\$1" '\$1 == f && \$3 == "swap" {found=1} END {exit !found}' /etc/fstab 2>/dev/null; }
        keep_swap() {   # FILE: only root reads it, and it is back after a reboot
          asroot chmod 600 "\$1" || return 1
          if ! in_fstab "\$1" && [ -z "\$(systemctl show -p FragmentPath --value "\$(systemd-escape -p --suffix=swap "\$1")" 2>/dev/null)" ]; then
            if [ -n "\$(tail -c1 /etc/fstab 2>/dev/null)" ]; then echo | asroot tee -a /etc/fstab >/dev/null; fi
            echo "\$1 none swap sw,nofail 0 0" | asroot tee -a /etc/fstab >/dev/null || return 1
          fi
        }
        make_swap() {   # MB. Under another name until it is ready, so a half-made one is never taken for swap.
          asroot rm -f {$file}.new
          { asroot fallocate -l "\$1M" {$file}.new 2>/dev/null || asroot dd if=/dev/zero of={$file}.new bs=1M count="\$1" status=none; } \\
            && asroot chmod 600 {$file}.new && asroot mkswap {$file}.new >/dev/null && asroot mv {$file}.new {$file} && asroot swapon {$file}
        }
        swap_setup() {
          wanted="{$set}"
          grep -qs 'Raspberry Pi' /proc/device-tree/model && return 0   # it gets zram: a swap file wears out the SD card
          systemd-detect-virt -cq 2>/dev/null && return 0               # a container uses its host's
          if [ "\$(wc -l </proc/swaps)" -gt 1 ]; then
            for f in \$(awk 'NR > 1 && \$2 == "file" {print \$1}' /proc/swaps); do keep_swap "\$f" || echo "step=! \$f could not be made ready for a reboot"; done
            echo "step=swap already there (\$(awk 'NR > 1 {s += \$3} END {printf "%.1f", s / 1048576}' /proc/swaps) GB)"
            return 0
          fi
          if [ "\$wanted" = 0 ]; then echo "step=no swap, as config/server-kit.php says"; return 0; fi
          if [ -e {$file} ]; then
            if [ "\$(asroot blkid -p -s TYPE -o value {$file} 2>/dev/null)" != swap ]; then echo "step=! no swap made: {$file} is there, but isn't swap. Remove or rename it, then run setup again"; return 0; fi
            if ! asroot swapon {$file} 2>/dev/null; then echo "step=! {$file} is there, but could not be switched on"; return 0; fi
            keep_swap {$file} || true
            echo "step=swap file {$file} switched on again"
            return 0
          fi
          free=\$(df -Pm / | awk 'NR == 2 {print \$4}')
          if [ -n "\$wanted" ]; then
            size=\$wanted
            if [ "\$size" -gt \$((free / 2)) ]; then echo "step=! no swap made: \$size MB is more than half of the free disk space (\$free MB)"; return 0; fi
          else
            size=\$(awk '/^MemTotal:/ {gb = int((\$2 + 1048575) / 1048576); print gb * 1024}' /proc/meminfo)
            [ "\$size" -ge {$min} ] || size={$min}
            [ "\$size" -le {$max} ] || size={$max}
            [ "\$size" -le \$((free / 10)) ] || size=\$((free / 10))
            if [ "\$size" -lt {$min} ]; then echo "step=! no swap made: it may take a tenth of the free disk space, and there is only \$free MB free"; return 0; fi
          fi
          if out=\$(make_swap "\$size" 2>&1); then
            keep_swap {$file} || echo "step=! {$file} could not be made ready for a reboot"
            echo "vm.swappiness = 10" | asroot tee {$sysctl} >/dev/null
            asroot sysctl -q -p {$sysctl} >/dev/null 2>&1 || true
            echo "step=swap file {$file} made (\$size MB), used only when memory runs short"
          else
            asroot rm -f {$file} {$file}.new
            echo "step=! no swap made: \$(printf '%s' "\$out" | tail -n 1)"
          fi
        }
        swap_setup || true
        SH;
    }

    /** What the health check needs to know (asroot is there already). */
    public static function read(): string
    {
        return <<<'SH'
        awk '/^(MemTotal|SwapTotal|SwapFree):/ {sub(":", "", $1); print $1 "=" $2}' /proc/meminfo
        echo "free=$(df -Pm / | awk 'NR == 2 {print $4}')"
        grep -qs 'Raspberry Pi' /proc/device-tree/model && echo "pi=yes"
        systemd-detect-virt -cq 2>/dev/null && echo "container=yes"
        for f in $(awk 'NR > 1 && $2 == "file" {print $1}' /proc/swaps); do
          case "$(asroot stat -c %a "$f" 2>/dev/null)" in ''|*00) ;; *) echo "readable=$f";; esac
          awk -v f="$f" '$1 == f && $3 == "swap" {found=1} END {exit !found}' /etc/fstab 2>/dev/null \
            || [ -n "$(systemctl show -p FragmentPath --value "$(systemd-escape -p --suffix=swap "$f")" 2>/dev/null)" ] || echo "temporary=$f"
        done
        echo "waiting=$(sed -n 's/^some .*avg300=\([0-9.]*\).*/\1/p' /proc/pressure/memory 2>/dev/null)"
        echo "waited=$(sed -n 's/^some .*total=\([0-9]*\).*/\1/p' /proc/pressure/memory 2>/dev/null)"   # microseconds since the start
        echo "up=$(cut -d. -f1 /proc/uptime 2>/dev/null)"
        echo "killed=$(asroot journalctl _TRANSPORT=kernel --since '-7 days' -o short-unix --no-pager 2>/dev/null | sed -n 's/^\([0-9]*\)[. ].*[Oo]ut of memory: Killed process [0-9]* (\(.*\)), .*/\1 \2/p;s/^\([0-9]*\)[. ].*[Oo]ut of memory: Killed process [0-9]* (\([^)]*\)) .*/\1 \2/p' | tail -n 1)"
        SH;
    }
}
