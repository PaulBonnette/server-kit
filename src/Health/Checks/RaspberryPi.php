<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * A Raspberry Pi's own health: how hot it is, whether the power supply keeps up
 * (under-voltage is the most common Pi fault), whether it slowed itself down to
 * cool off, and whether the SD card has reported errors since boot.
 *
 * `vcgencmd get_throttled` is a bit field: bits 0-3 say what is happening now,
 * bits 16-19 what has happened since boot.
 *   0 under-voltage   1 clock capped   2 throttled   3 soft temperature limit
 */
class RaspberryPi extends Check
{
    public function name(): string
    {
        return 'pi';
    }

    public function category(): string
    {
        return 'system';
    }

    public function advice(Server $server): ?string
    {
        return 'Check the power supply, cable, cooling and SD card: the message above says which';
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        model=$(tr -d '\0' 2>/dev/null </proc/device-tree/model)
        echo "model=$model"
        case "$model" in "Raspberry Pi"*) ;; *) exit 0;; esac
        echo "arch=$(dpkg --print-architecture 2>/dev/null || uname -m)"
        echo "temp=$(cat /sys/class/thermal/thermal_zone0/temp 2>/dev/null)"
        t=$(asroot vcgencmd get_throttled 2>/dev/null | cut -d= -f2)
        echo "throttled=$t"
        echo "sderrors=$(asroot journalctl -k -b -q --no-pager 2>/dev/null | grep -ciE 'mmc[0-9].*(error|timeout|crc)|EXT4-fs error|I/O error, dev mmcblk')"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $model = trim((string) ($p['model'] ?? ''));
        if (! str_starts_with($model, 'Raspberry Pi')) {
            return Result::ok('not a Raspberry Pi');
        }

        $label = trim(preg_replace('/^Raspberry Pi\s*/', 'Pi ', $model).' '.($p['arch'] ?? ''));
        $temp = isset($p['temp']) && ctype_digit($p['temp']) ? round(((int) $p['temp']) / 1000, 1) : null;
        $warnAt = (float) $server->setting('pi.max_temp', 70);
        $problems = [];

        if ($temp !== null && $temp >= 80) {
            $problems[] = Result::fail("{$temp}°C: the Pi slows itself down from 80°C (a heatsink, a fan or more air would help)");
        } elseif ($temp !== null && $temp >= $warnAt) {
            $problems[] = Result::warn("{$temp}°C is hot (warns from {$warnAt}°C)");
        }

        $power = ', power ok';
        $throttled = $p['throttled'] ?? '';
        if (preg_match('/^0x([0-9a-f]+)$/i', $throttled, $m)) {
            $bits = hexdec($m[1]);
            $now = [];
            $since = [];
            foreach ([0 => 'under-voltage', 1 => 'clock capped', 2 => 'throttled', 3 => 'temperature limit'] as $bit => $what) {
                if ($bits & (1 << $bit)) {
                    $now[] = $what;
                }
                if ($bits & (1 << ($bit + 16))) {
                    $since[] = $what;
                }
            }
            if ($now !== []) {
                $problems[] = Result::fail('right now: '.implode(', ', $now).($bits & 1 ? ' (use a better power supply and cable)' : ''));
                $power = ', power: '.implode(', ', $now);
            } elseif ($since !== []) {
                $problems[] = Result::warn('since boot: '.implode(', ', $since).($bits & (1 << 16) ? ' (a weak power supply or cable)' : ''));
                $power = ', power: '.implode(', ', $since).' since boot';
            }
        } else {
            $power = '';   // can't read it: leave it out
        }

        $errors = (int) ($p['sderrors'] ?? 0);
        if ($errors > 0) {
            $problems[] = Result::warn("{$errors} SD card error".($errors === 1 ? '' : 's').' in the kernel log since boot (a worn or poor card)');
        }

        $summary = $label.($temp !== null ? ", {$temp}°C" : '').$power;
        $result = Result::worst($problems, $summary);

        return new Result($result->status, $problems === [] ? $summary : $summary.': '.$result->message, $result->details);
    }
}
