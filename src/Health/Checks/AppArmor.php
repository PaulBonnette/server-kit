<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Ubuntu's AppArmor limits what a program may do, even as root. Is it on, and do the running programs that have rules
 * follow them? Most programs have none (Caddy, PHP and SSH don't), so that is no problem here.
 */
class AppArmor extends Check
{
    public function name(): string
    {
        return 'apparmor';
    }

    public function category(): string
    {
        return 'security';
    }

    public function advice(Server $server): ?string
    {
        return "See: composer server run --server={$server->name} -- sudo aa-status";
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        if systemd-detect-virt -cq 2>/dev/null; then echo "container=yes"; exit 0; fi
        grep -qs 'Raspberry Pi' /proc/device-tree/model && echo "pi=yes"
        echo "enabled=$(cat /sys/module/apparmor/parameters/enabled 2>/dev/null)"
        grep -qE '(^| )(apparmor=0|(security|lsm)=)' /proc/cmdline && echo "cmdline=yes"
        command -v aa-status >/dev/null && echo "installed=yes"
        echo "service=$(systemctl is-active apparmor 2>/dev/null)"
        # Rules switched off by hand, for a program that runs. Older systems come with those of rsyslogd off.
        . /etc/os-release
        for f in /etc/apparmor.d/disable/*; do
          [ -e "$f" ] || [ -L "$f" ] || continue
          n=${f##*/}
          if [ "$n" = usr.sbin.rsyslogd ] && { [ "$ID" != ubuntu ] || [ "${VERSION_ID%%.*}" -lt 24 ]; }; then continue; fi
          p=$(pgrep -o -x "$(printf '%s' "${n##*.}" | cut -c1-15)" 2>/dev/null) || continue
          echo "disabled=$n $(ps -o unit= -p "$p" | tr -d ' ')"
        done
        ps -eo pid=,unit= 2>/dev/null | awk '$2 ~ /\.service$/ {print "unit=" $1 " " $2}'
        echo "status=$(asroot aa-status --json 2>&1 | tr -d '\n')"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        if (isset($p['container'])) {
            return Result::skip('a container: its host has AppArmor');
        }
        if (! isset($p['enabled'])) {
            return Result::warn('could not read whether AppArmor is on', array_slice($output->lines(), 0, 3));
        }
        $run = "composer server run --server={$server->name} --";
        if ($p['enabled'] !== 'Y') {
            return match (true) {
                isset($p['pi']) => Result::skip('off, as Raspberry Pi OS comes'),
                isset($p['cmdline']) => Result::fail('off: switched off in the settings the server starts with')
                    ->withHint("See: {$run} grep -rnE 'apparmor=|security=|lsm=' /etc/default/grub /etc/default/grub.d  (take that setting out, then run sudo update-grub and reboot)"),
                default => Result::fail('off: the kernel runs without it')->withHint("See: {$run} sudo journalctl -k -g apparmor -n 20"),
            };
        }
        if (! isset($p['installed'])) {
            return Result::fail('no program is limited: the package apparmor is missing')->withHint("Run: {$run} sudo apt-get install -y apparmor");
        }
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }
        $status = json_decode($p['status'] ?? '', true);
        if (! is_array($status) || ! is_array($status['profiles'] ?? null)) {
            return Result::warn('could not read the rules', [substr($p['status'] ?? '', 0, 200)]);
        }
        $modes = array_count_values(array_map(strval(...), $status['profiles']));
        if (($p['service'] ?? '') !== 'active' || ($modes['enforce'] ?? 0) === 0) {
            return Result::fail(($p['service'] ?? '') === 'active' ? 'no rules are in force' : 'its service is not running, so rules are missing after a reboot')
                ->withHint("Run: {$run} sudo systemctl enable --now apparmor  (still so? sudo systemctl reload apparmor)");
        }

        return $this->programs($server, $output, $status, $modes);
    }

    /**
     * @param  array<string, mixed>  $status  what aa-status --json says
     * @param  array<string, int>  $modes  how many rules are in each mode
     */
    private function programs(Server $server, Output $output, array $status, array $modes): Result
    {
        $run = "composer server run --server={$server->name} --";
        $listed = fn (string $key) => array_map(fn ($l) => substr($l, strlen($key) + 1), array_values(array_filter($output->lines(), fn ($l) => str_starts_with($l, "{$key}="))));
        $units = [];
        foreach ($listed('unit') as $line) {
            [$pid, $unit] = explode(' ', $line, 2) + [1 => ''];
            $units[$pid] = $unit;
        }

        $protected = $results = $reporting = [];
        foreach ((array) ($status['processes'] ?? []) as $program => $processes) {
            $program = (string) $program;
            $name = basename($program);
            foreach (isset($processes['status']) ? [$processes] : (array) $processes as $process) {   // one, or a list of them
                $rules = (string) ($process['profile'] ?? '');
                $mode = (string) ($process['status'] ?? '');
                if ($mode === 'enforce') {
                    $protected[$name] = $name;
                } elseif ($mode === 'complain') {
                    $reporting[$name] = $name;
                    $results["{$name} report"] = Result::warn("{$name} may do anything: its rules only report")
                        ->withHint("Run: {$run} 'sudo apt-get install -y apparmor-utils && sudo aa-enforce {$program}'");
                } elseif ($mode === 'unconfined' && ! in_array('unconfined', [$status['profiles'][$rules] ?? '', $status['profiles'][$program] ?? '', $status['profiles'][$name] ?? ''], true)) {
                    // Rules that limit nothing are Ubuntu's own way to name a program; this one has real ones.
                    $unit = $units[(string) ($process['pid'] ?? '')] ?? '';
                    $results["{$name} outside"] = Result::warn("{$name} runs outside its rules: it started before they were loaded")
                        ->withHint($unit === '' ? "Run: {$run} sudo reboot" : "Run: {$run} sudo systemctl restart {$unit}");
                }
            }
        }
        foreach ($listed('disabled') as $line) {
            [$file, $unit] = explode(' ', $line, 2) + [1 => ''];
            $name = (string) preg_replace('/^.*\./', '', $file);
            $restart = str_ends_with($unit, '.service') ? " && sudo systemctl restart {$unit}" : '';
            $results["{$name} disabled"] = Result::warn("{$name} may do anything: its rules are switched off")
                ->withHint("Run: {$run} 'sudo rm /etc/apparmor.d/disable/{$file} && sudo systemctl reload apparmor{$restart}'");
        }

        sort($protected);
        $idle = array_diff(array_map(fn ($rules) => basename((string) $rules), array_keys($status['profiles'], 'complain', true)), $reporting);
        $details = ["{$modes['enforce']} sets of rules in force, most for programs that don't run now"];
        if ($idle !== []) {
            $details[] = "only report, for programs that don't run: ".implode(', ', $idle);
        }
        $count = count($protected);
        $fine = Result::ok($count === 0 ? 'on; no running program has rules' : "on, protects {$count} running ".($count === 1 ? 'program' : 'programs').': '.implode(', ', $protected), $details);

        return $results === [] ? $fine : Result::worst(array_values($results));
    }
}
