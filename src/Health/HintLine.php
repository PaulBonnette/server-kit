<?php

namespace PaulBonnette\ServerKit\Health;

/**
 * One line of a check's advice as the report shows it: a label (Fix, or Why for a command that only looks), the
 * command to copy, and a comment, always in parentheses so it can't be taken for part of the command.
 *   "Rebuild it: composer server cache --server=web"
 *     → ['Fix', 'composer server cache --server=web', 'rebuild it']
 * Advice is written "Before: command  (after)": words after a command go in parentheses (HintLineTest checks).
 */
final class HintLine
{
    /** What a command does, for advice that is only the command. */
    private const DOES = [
        'setup' => 'puts it right on the server, asking about each part',
        'deploy' => 'puts your committed code on the server',
        'env' => 'opens the server\'s .env in an editor',
        'cache' => 'rebuilds Laravel\'s caches',
        'alerts' => 'sets up the messages about logins',
        'user' => 'sets up the admin login; keep this terminal open until a new login works',
        'backups' => 'sets up and checks the backups',
        'hooks' => 'checks the code before every git push on this computer',
        'config' => 'shows how your config differs from server-kit\'s',
        'edit' => 'changes .env on this computer',
        'key' => 'adds an SSH key to the server',
        'vault' => 'sets up the backup server',
        'health' => 'checks again',
        'excuse' => 'says why it is all right; health keeps showing the reason',
        'sitemap' => 'adds a sitemap made every night, or makes it now',
        'links' => 'follows every link on the site',
        'probes' => 'shows attack attempts, for you to review',
        'run' => 'runs it on the server',
    ];

    /** @return array{0: string, 1: string, 2: string} label, text, comment */
    public static function parse(string $line): array
    {
        $line = trim($line);
        if (preg_match('/^(.*?)((?:cd \S+ && )?(?:\bcomposer server\b|\bssh-keygen\b|(?<=&& )git ).*)$/u', $line, $m) !== 1) {
            return [preg_match('/^(why|see)\b/i', $line) === 1 ? 'Why' : 'Fix', $line, ''];
        }
        $before = trim(rtrim(trim($m[1]), ':'));
        $command = trim($m[2]);
        $comment = '';
        if (preg_match('/^(.*?)\s+\((.+)\)\.?$/u', $command, $p) === 1) {   // it already has one: keep it
            $command = trim($p[1]);
            $comment = $p[2];
        }
        $before = rtrim((string) preg_replace("~(^|(?<=[.;])\s+)run$~i", "", $before), ". ");   // "Run:" says nothing the arrow doesn't
        // Lower case, but not for a name: PHP-FPM.
        $before = preg_match('/^\p{Lu}\p{Ll}/u', $before) === 1 ? mb_strtolower(mb_substr($before, 0, 1)).mb_substr($before, 1) : $before;
        $label = preg_match('/^(why|see)\b/i', $before) === 1 || str_contains($command, ' run ') && preg_match('/\b(journalctl|tail|cat|ls|grep)\b/', $command) === 1 ? 'Why' : 'Fix';
        $comment = implode('; ', array_filter([$label === 'Why' ? preg_replace('/^(why|see why)\b\s*/i', '', $before) : $before, $comment]));
        if ($comment === '') {
            preg_match('/composer server ([a-z]+)/', $command, $name);
            $comment = $label === 'Why' ? 'shows why; changes nothing' : (self::DOES[$name[1] ?? ''] ?? 'the command to run');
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
