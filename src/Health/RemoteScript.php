<?php

namespace PaulBonnette\ServerKit\Health;

/**
 * Bundles many check commands into one bash script and splits the output back.
 */
final class RemoteScript
{
    public const MARK = '@@SERVER-KIT@@';

    /** Checks that run at the same time on a server: most of their time is waiting, and a small server must keep up. */
    public const AT_ONCE = 4;

    /**
     * A few commands run at the same time, and what each says is printed whole, in the order given. It waits in a pipe,
     * not in a file: a full disk must not stop the check that says so. The site goes first (nice).
     *
     * Checks with the same command share it: it runs once.
     *
     * @param  array<string, string>  $commands  check name => command
     * @param  list<string>  $slow  the names of slow ones: they start first and are printed last, so no other waits for them
     */
    public static function build(array $commands, array $slow = []): string
    {
        $mark = self::MARK;
        $script = <<<BASH
        export LC_ALL=C
        export PATH="\$PATH:/usr/local/sbin:/usr/sbin:/sbin"
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        # Run a systemd tool; if it can't reach the system bus as this user (no D-Bus), ask as root.
        bus() { _o=\$("\$@" 2>&1); _r=\$?; case "\$_o" in *"Failed to connect to"*bus*) asroot "\$@" 2>/dev/null; return \$?;; esac; [ -n "\$_o" ] && printf '%s\\n' "\$_o"; return \$_r; }
        renice -n 10 \$\$ >/dev/null 2>&1
        echo "{$mark} META now=\$(date +%s)"

        BASH;

        $print = fn (int $i) => "cat <&\${c{$i}}; exec {c{$i}}<&-\n";
        $shared = [];   // command => the checks that want it
        foreach ($commands as $name => $command) {
            $shared[$command][] = $name;
        }
        $commands = $starts = [];
        foreach ($shared as $command => $names) {
            $commands[implode(',', $names)] = (string) $command;
            if (array_intersect($names, $slow) !== []) {
                $starts[] = implode(',', $names);
            }
        }

        $first = array_slice(array_intersect_key($commands, array_flip($starts)), 0, self::AT_ONCE - 1, true);
        $apart = count($first);
        $i = 0;
        foreach ($first + $commands as $name => $command) {
            if ($i >= self::AT_ONCE) {
                $script .= $print($i - self::AT_ONCE + $apart);   // the oldest one ends before the next one starts
            }
            $script .= "check{$i}() {\necho '{$mark} BEGIN {$name}'\n";
            $script .= "( {$command}\n) </dev/null 2>&1\n";
            $script .= "_r=\$?; echo; echo \"{$mark} END {$name} \$_r\"\n}\n";
            $script .= "exec {c{$i}}< <(check{$i})\n";
            $i++;
        }
        $printed = max(0, $i - self::AT_ONCE);
        foreach ([...array_slice(range(0, $i), $apart + $printed, $i - $apart - $printed), ...array_slice(range(0, $i), 0, $apart)] as $left) {
            $script .= $print($left);
        }

        return $script;
    }

    /**
     * @return array{outputs: array<string, Output>, now: ?int}
     */
    public static function parse(string $stdout): array
    {
        $outputs = [];
        $now = null;
        $current = null;
        $buffer = [];

        foreach (preg_split('/\R/', $stdout) as $line) {
            if (! str_starts_with($line, self::MARK)) {
                if ($current !== null) {
                    $buffer[] = $line;
                }

                continue;
            }

            $parts = explode(' ', trim(substr($line, strlen(self::MARK))));
            switch ($parts[0]) {
                case 'META':
                    if (preg_match('/now=(\d+)/', $line, $m)) {
                        $now = (int) $m[1];
                    }
                    break;
                case 'BEGIN':
                    $current = $parts[1] ?? null;
                    $buffer = [];
                    break;
                case 'END':
                    if ($current !== null && ($parts[1] ?? null) === $current) {
                        foreach (explode(',', $current) as $name) {
                            $outputs[$name] = new Output(trim(implode("\n", $buffer)), (int) ($parts[2] ?? 0));
                        }
                    }
                    $current = null;
                    $buffer = [];
                    break;
            }
        }

        return ['outputs' => $outputs, 'now' => $now];
    }
}
