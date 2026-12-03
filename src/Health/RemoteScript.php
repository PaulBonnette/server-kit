<?php

namespace PaulBonnette\ServerKit\Health;

/**
 * Bundles many check commands into one bash script and splits the output back.
 */
final class RemoteScript
{
    public const MARK = '@@SERVER-KIT@@';

    /** @param  array<string, string>  $commands  check name => command */
    public static function build(array $commands): string
    {
        $mark = self::MARK;
        $script = <<<BASH
        export LC_ALL=C
        export PATH="\$PATH:/usr/local/sbin:/usr/sbin:/sbin"
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        # Run a systemd tool; if it can't reach the system bus as this user (no D-Bus), ask as root.
        bus() { _o=\$("\$@" 2>&1); _r=\$?; case "\$_o" in *"Failed to connect to"*bus*) asroot "\$@" 2>/dev/null; return \$?;; esac; [ -n "\$_o" ] && printf '%s\\n' "\$_o"; return \$_r; }
        echo "{$mark} META now=\$(date +%s)"

        BASH;

        foreach ($commands as $name => $command) {
            $script .= "echo '{$mark} BEGIN {$name}'\n";
            $script .= "( {$command}\n) </dev/null 2>&1\n";
            $script .= "echo \"{$mark} END {$name} \$?\"\n";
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
            switch ($parts[0] ?? '') {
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
                        $outputs[$current] = new Output(trim(implode("\n", $buffer)), (int) ($parts[2] ?? 0));
                    }
                    $current = null;
                    $buffer = [];
                    break;
            }
        }

        return ['outputs' => $outputs, 'now' => $now];
    }
}
