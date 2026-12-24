<?php

namespace PaulBonnette\ServerKit\Health;

/**
 * One line of a check's advice as the report shows it: a label (Fix, or Why for a command that only looks), the
 * command to copy, and what the words before it said as a comment in parentheses.
 *   "Restart it: composer server fix --server=web --check=caddy"
 *     → ['Fix', 'composer server fix --server=web --check=caddy', 'restart it']
 */
final class HintLine
{
    /** @return array{0: string, 1: string, 2: string} label, text, comment */
    public static function parse(string $line): array
    {
        $line = trim($line);
        if (preg_match('/^(.*?)\b(composer server\b.*)$/u', $line, $m) !== 1) {
            return [preg_match('/^(why|see)\b/i', $line) === 1 ? 'Why' : 'Fix', $line, ''];
        }
        $before = trim(rtrim(trim($m[1]), ':'));
        $command = trim($m[2]);
        $comment = '';
        if (preg_match('/^(.*?)\s+\((.+)\)$/u', $command, $p) === 1) {   // it already has one: keep it
            $command = trim($p[1]);
            $comment = $p[2];
        }
        $before = strcasecmp($before, 'run') === 0 ? '' : $before;   // "Run:" says nothing the arrow doesn't
        $before = $before === '' ? '' : mb_strtolower(mb_substr($before, 0, 1)).mb_substr($before, 1);
        $label = preg_match('/^(why|see)\b/i', $before) === 1 || str_contains($command, ' run ') && preg_match('/\b(journalctl|tail|cat|ls|grep)\b/', $command) === 1 ? 'Why' : 'Fix';
        $comment = implode('; ', array_filter([$label === 'Why' ? preg_replace('/^(why|see why)\b\s*/i', '', $before) : $before, $comment]));

        return [$label, $command, $comment];
    }
}
