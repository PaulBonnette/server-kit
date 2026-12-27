<?php

namespace PaulBonnette\ServerKit\Health;

/**
 * One line of a check's advice as the report shows it: a label (Fix, Excuse, or Why for a command that only looks),
 * the command to copy, and a comment, always in parentheses so it can't be taken for part of the command. A comment
 * says what you need to know for this problem, not what the command does: its name says that.
 *   "Rebuild it: composer server cache --server=web"
 *     → ['Fix', 'composer server cache --server=web', 'rebuild it']
 * Advice is written "Before: command  (after)": words after a command go in parentheses (HintLineTest checks).
 */
final class HintLine
{
    /** @return array{0: string, 1: string, 2: string} label, text, comment */
    public static function parse(string $line): array
    {
        $line = trim($line);
        if (preg_match('/^(.*?)((?:cd (?:\'[^\']*\'|\S+) && )?(?:\bcomposer server\b|\bssh-keygen\b|(?<=&& )git ).*)$/u', $line, $m) !== 1) {
            return [preg_match('/^(why|see)\b/i', $line) === 1 ? 'Why' : 'Fix', $line, ''];
        }
        $before = trim(rtrim(trim($m[1]), ':'));
        $command = trim($m[2]);
        $comment = '';
        if (preg_match('/^(.*?)\s+\((.+)\)\.?$/u', $command, $p) === 1) {   // it already has one: keep it
            $command = trim($p[1]);
            $comment = $p[2];
        }
        $before = rtrim((string) preg_replace("~(^|(?<=[.;])\s+)run$~i", '', $before), '. ');   // "Run:" says nothing the arrow doesn't
        // Lower case, but not for a name: PHP-FPM.
        $before = preg_match('/^\p{Lu}\p{Ll}/u', $before) === 1 ? mb_strtolower(mb_substr($before, 0, 1)).mb_substr($before, 1) : $before;
        $label = preg_match('/^(why|see)\b/i', $before) === 1 || str_contains($command, ' run ') && preg_match('/\b(journalctl|tail|cat|ls|grep)\b/', $command) === 1 ? 'Why' : 'Fix';
        $label = str_contains($command, 'composer server excuse') ? 'Excuse' : $label;
        $comment = implode('; ', array_filter([$label === 'Why' ? preg_replace('/^(why|see why)\b\s*/i', '', $before) : $before, $comment]));
        if ($comment === '' && $label === 'Why') {
            $comment = 'shows why; changes nothing';
        }

        return [$label, $command, self::flat($comment)];
    }

    /** As the terminal shows it, after the label: the command, then its comment in grey. */
    public static function show(string $text, string $comment): string
    {
        return "<fg=cyan>{$text}</>".($comment !== '' ? "  <fg=gray>({$comment})</>" : '');
    }

    /** No parentheses inside the parentheses: "reboot (it is down for a minute)" → "reboot: it is down for a minute". */
    private static function flat(string $comment): string
    {
        return (string) preg_replace(['/\s*\(([^()]*)\)$/', '/\s*\(([^()]*)\)/'], [': $1', ', $1,'], $comment);
    }
}
