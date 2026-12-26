<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;

/**
 * Edits SERVER_KIT_n_* lines in a .env file's text. Whatever it changes, the
 * server-kit settings start with the notice and the settings for every server
 * (added first when they're missing), and every server says its type.
 */
final class EnvFile
{
    public const NOTICE = '# server-kit is a work in progress: not recommended for servers you care about yet.';

    /** Where a server's code comes from: said once, above the first server. */
    public const SOURCE_COMMENT = "# Where a server's code comes from: SERVER_KIT_n_SOURCE. Leave it out to use this project's own git remote 'origin'.\n"
        ."#   SERVER_KIT_n_SOURCE=git@github.com:you/project.git   a git repository: the server clones it\n"
        .'#   SERVER_KIT_n_SOURCE=~/project                        a folder on this computer: copied to the server with rsync';

    public const SSH_FROM_COMMENT = "# Who may SSH into the servers (server-kit firewall): IPs or CIDR ranges, comma separated. For example:\n"
        ."#   SERVER_KIT_SSH_FROM=203.0.113.7                               one address\n"
        .'#   SERVER_KIT_SSH_FROM=home=203.0.113.7,office=198.51.100.0/24   an address and a range, each with a label to remember it by';

    /**
     * The project's .env file: Laravel's environment file (base path unless
     * changed; selftest points it at its own).
     */
    public static function path(\Illuminate\Contracts\Container\Container $app): string
    {
        return method_exists($app, 'environmentFilePath') ? $app->environmentFilePath() : $app->basePath('.env');
    }

    /**
     * What is wrong with the names in a .env, or null: a name used twice (whatever its case) or not written in
     * capitals. Only names and line numbers are told, never a value (a line may hold a password).
     */
    public static function keyProblems(string $content): ?string
    {
        $lines = [];
        $problems = [];
        foreach (preg_split('/\R/', $content) ?: [] as $i => $line) {
            if (! preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=/', $line, $m)) {
                continue;
            }
            $lines[strtoupper($m[1])][] = $i + 1;
            if ($m[1] !== strtoupper($m[1])) {
                $problems[] = "{$m[1]} (line ".($i + 1).') is not in capitals: write it as '.strtoupper($m[1]).'.';
            }
        }
        foreach ($lines as $key => $at) {
            if (count($at) > 1) {
                $last = array_pop($at);
                $problems[] = "{$key} is on lines ".implode(', ', $at)." and {$last}: only one counts, so remove the one you don't want.";
            }
        }

        return $problems === [] ? null : ".env has names that need fixing (edit the file, then run this again):\n  ".implode("\n  ", $problems);
    }

    /** The .env a server's lines are in: its own folder's when SERVER_KIT_PROJECTS listed it, else this one's. */
    public static function pathFor(\Illuminate\Contracts\Container\Container $app, \PaulBonnette\ServerKit\Servers\Server $server): string
    {
        $home = (string) $server->setting('home', '');

        return $home !== '' ? "{$home}/.env" : self::path($app);
    }

    /** Whatever server-kit changes in .env: the notice and SSH_FROM first, and every server with its type. */
    public static function tidy(string $content): string
    {
        return self::withTypes(self::withHeader(self::withAliases($content)));
    }

    /** The old SERVER_KIT_n_NAME, renamed SERVER_KIT_n_ALIAS where the server has no ALIAS line. */
    public static function withAliases(string $content): string
    {
        return (string) preg_replace_callback('/^SERVER_KIT_(\d+)_NAME=/m', function ($m) use ($content) {
            return preg_match("/^SERVER_KIT_{$m[1]}_ALIAS=/m", $content) ? $m[0] : "SERVER_KIT_{$m[1]}_ALIAS=";
        }, $content);
    }

    /**
     * Every server says its type, right after its alias, even the default
     * laravel-caddy.
     */
    public static function withTypes(string $content): string
    {
        preg_match_all('/^SERVER_KIT_(\d+)_([A-Z_]+)=(.*)$/m', $content, $lines, PREG_SET_ORDER);
        $keys = [];
        foreach ($lines as [, $n, $key, $value]) {
            $keys[(int) $n][$key] = self::value($value);
        }
        foreach ($keys as $n => $server) {
            if (($server['HOST'] ?? '') === '' || isset($server['TYPE'])) {
                continue;
            }
            $content = self::set($content, $n, 'TYPE', ServerRepository::DEFAULT_TYPE);
        }

        return $content;
    }

    /**
     * The notice and SERVER_KIT_SSH_FROM, before the first server-kit line (or
     * at the end), when they aren't there yet. Lines already there stay where they are.
     */
    public static function withHeader(string $content): string
    {
        $hasNotice = str_contains($content, self::NOTICE);
        $hasSshFrom = preg_match('/^SERVER_KIT_SSH_FROM=/m', $content) === 1;
        if ($hasNotice && $hasSshFrom) {
            return $content;
        }

        $block = ($hasNotice ? '' : self::NOTICE."\n").($hasSshFrom ? '' : self::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=\n");
        if (! $hasNotice && $hasSshFrom) {
            // Right above SERVER_KIT_SSH_FROM (and its comment).
            $at = preg_match('/^(?:#.*\n)*SERVER_KIT_SSH_FROM=/m', $content, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : 0;

            return substr($content, 0, $at).$block.substr($content, $at);
        }
        if ($hasNotice) {
            // Right below the notice.
            $at = strpos($content, self::NOTICE) + strlen(self::NOTICE) + 1;

            return substr($content, 0, $at).$block.substr($content, $at);
        }
        // Before the first server-kit line (a comment just above it goes with it), or at the end.
        if (preg_match('/^(?:#.*\n)?SERVER_KIT_/m', $content, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1];
            $gap = $at > 1 && substr($content, $at - 2, 2) !== "\n\n" ? "\n" : '';

            return substr($content, 0, $at).$gap.$block."\n".substr($content, $at);
        }
        $content = rtrim($content, "\n");

        return ($content === '' ? '' : $content."\n\n").$block;
    }

    /**
     * Set SERVER_KIT_n_USER for the server whose SERVER_KIT_n_ALIAS is $server.
     * Returns the new text, or null if no ALIAS line names that server.
     */
    public static function setServerUser(string $content, string $server, string $user): ?string
    {
        return self::setServerValue($content, $server, 'USER', $user);
    }

    /**
     * Set SERVER_KIT_n_{KEY} for the server named $server (replaced, or added
     * after that server's last line). Null if no ALIAS line names that server.
     */
    public static function setServerValue(string $content, string $server, string $key, string $value): ?string
    {
        $n = self::serverIndex($content, $server);

        return $n === null ? null : self::tidy(self::set($content, $n, $key, $value));
    }

    /** Take the server's SERVER_KIT_n_{KEY} line out. Null if no ALIAS line names that server. */
    public static function removeServerValue(string $content, string $server, string $key): ?string
    {
        $n = self::serverIndex($content, $server);

        return $n === null ? null : (string) preg_replace("/^SERVER_KIT_{$n}_{$key}=.*(?:\R|\z)/m", '', $content);
    }

    /** Whether the server's SERVER_KIT_n_{KEY} line exists, even with an empty value. */
    public static function hasServerValue(string $content, string $server, string $key): bool
    {
        $n = self::serverIndex($content, $server);

        return $n !== null && preg_match("/^SERVER_KIT_{$n}_{$key}=/m", $content) === 1;
    }

    /**
     * Add a server. Reuses a numbered block that has no HOST yet (as copied from
     * .env.example); otherwise appends SERVER_KIT_{next}_*.
     *
     * @param  array<string, string>  $values  e.g. ['ALIAS' => 'production', 'HOST' => '...', 'USER' => 'root']
     * @return array{0: string, 1: int} the new text and the server's number
     */
    public static function addServer(string $content, array $values): array
    {
        $content = self::tidy($content);
        preg_match_all('/^SERVER_KIT_(\d+)_([A-Z_]+)=(.*)$/m', $content, $lines, PREG_SET_ORDER);
        $hosts = [];
        foreach ($lines as [, $n, $key, $value]) {
            $hosts[(int) $n] ??= '';
            if ($key === 'HOST') {
                $hosts[(int) $n] = self::value($value);
            }
        }
        ksort($hosts);

        $free = array_search('', $hosts, true);
        if ($free !== false) {
            foreach ($values as $key => $value) {
                $content = self::set($content, (int) $free, $key, $value);
            }

            return [$content, (int) $free];
        }

        $n = $hosts === [] ? 1 : max(array_keys($hosts)) + 1;
        $block = implode("\n", array_map(fn ($key, $value) => "SERVER_KIT_{$n}_{$key}={$value}", array_keys($values), $values));
        $content = rtrim($content, "\n");
        $header = $hosts === [] ? "# Servers for `composer server ...` (server-kit)\n".self::SOURCE_COMMENT."\n" : '';

        return [($content === '' ? '' : $content."\n\n").$header.$block."\n", $n];
    }

    /**
     * Add $address to the SSH sources: the server's own SERVER_KIT_n_SSH_FROM
     * line if it has one, otherwise SERVER_KIT_SSH_FROM.
     *
     * @return array{0: string, 1: string} the new text and the key that changed
     */
    public static function addSshFrom(string $content, string $server, string $address, ?string $label = null): array
    {
        $content = self::tidy($content);
        $key = 'SERVER_KIT_SSH_FROM';
        $n = self::serverIndex($content, $server);
        if ($n !== null && preg_match("/^SERVER_KIT_{$n}_SSH_FROM=/m", $content)) {
            $key = "SERVER_KIT_{$n}_SSH_FROM";
        }

        // The line is there: the server's own, or SERVER_KIT_SSH_FROM, which withHeader adds.
        preg_match("/^{$key}=(.*)$/m", $content, $line);
        $list = ServerList::entries(self::split($line[1] ?? '')[0]);   // as written: labels stay
        if (! in_array($address, ServerList::addresses($list), true)) {
            $list[] = $label !== null ? "{$label}={$address}" : $address;
        }

        return [self::replaceLine($content, $key, implode(',', $list)), $key];
    }

    /**
     * Set a setting for all servers (SERVER_KIT_{KEY}): replaced, or added with
     * its comment right after SERVER_KIT_SSH_FROM.
     */
    public static function setGlobal(string $content, string $key, string $value, string $comment): string
    {
        $content = self::tidy($content);
        $full = "SERVER_KIT_{$key}";
        if (preg_match("/^{$full}=/m", $content)) {
            return self::replaceLine($content, $full, $value);
        }

        return (string) preg_replace_callback('/^SERVER_KIT_SSH_FROM=.*$/m', fn ($m) => $m[0]."\n{$comment}\n{$full}={$value}", $content, 1);
    }

    /** The server's n in SERVER_KIT_n_*, from its SERVER_KIT_n_ALIAS line (or the old NAME), or null. */
    public static function serverIndex(string $content, string $server): ?int
    {
        $name = preg_quote($server, '/');

        return preg_match('/^SERVER_KIT_(\d+)_ALIAS=["\']?'.$name.'["\']?\s*(?:#.*)?$/m', $content, $m)
            || preg_match('/^SERVER_KIT_(\d+)_NAME=["\']?'.$name.'["\']?\s*(?:#.*)?$/m', $content, $m) ? (int) $m[1] : null;
    }

    private static function set(string $content, int $n, string $key, string $value): string
    {
        $full = "SERVER_KIT_{$n}_{$key}";
        if (preg_match("/^{$full}=/m", $content)) {
            return self::replaceLine($content, $full, $value);
        }
        // A new type goes right after the alias, where it's seen.
        if ($key === 'TYPE' && preg_match("/^SERVER_KIT_{$n}_ALIAS=.*$/m", $content)) {
            return (string) preg_replace_callback("/^SERVER_KIT_{$n}_ALIAS=.*$/m", fn ($m) => $m[0]."\n{$full}={$value}", $content, 1);
        }

        // Add it after the server's last line.
        preg_match_all("/^SERVER_KIT_{$n}_[A-Z0-9_]+=.*$/m", $content, $m, PREG_OFFSET_CAPTURE);
        [$last, $offset] = end($m[0]);
        $at = $offset + strlen($last);

        return substr($content, 0, $at)."\n{$full}={$value}".substr($content, $at);
    }

    /** The line gets its new value; a comment after the old one stays. */
    private static function replaceLine(string $content, string $key, string $value): string
    {
        return preg_replace_callback("/^{$key}=(.*)$/m", function ($m) use ($key, $value) {
            $comment = self::split($m[1])[1];

            return "{$key}={$value}".(str_starts_with($comment, '#') ? ' ' : '').$comment;
        }, $content, 1);
    }

    /**
     * What follows the = on a line, split as Laravel reads it: the value, and the
     * rest (spaces and a # comment). A # inside quotes belongs to the value.
     *
     * @return array{0: string, 1: string}
     */
    private static function split(string $text): array
    {
        if (preg_match('/^\s*("(?:\\\\.|[^"\\\\])*"|\'[^\']*\')/', $text, $m)) {
            return [$m[1], substr($text, strlen($m[0]))];
        }
        $value = rtrim(explode('#', $text, 2)[0]);

        return [$value, substr($text, strlen($value))];
    }

    /** A line's value without its quotes or comment. */
    private static function value(string $text): string
    {
        return trim(self::split($text)[0], " \t\"'");
    }
}
