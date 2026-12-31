<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Contracts\Container\Container;
use PaulBonnette\ServerKit\Health\Excuse;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;

/**
 * Edits SERVER_KIT_n_* lines in a .env file's text. Whatever it changes, the
 * server-kit settings start with the notice and the settings for every server
 * (added first when they're missing), and every server says its type.
 */
final class EnvFile
{
    public const NOTICE = '# '.Warning::NOTICE;

    /** What it said before (the first up to 0.1.1): replaced by the notice above. */
    private const OLD_NOTICES = [
        '# server-kit is a work in progress: not recommended for servers you care about yet.',
        '# server-kit is in beta. Not recommended for production servers yet.',
    ];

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
    public static function path(Container $app): string
    {
        return method_exists($app, 'environmentFilePath') ? $app->environmentFilePath() : $app->basePath('.env');
    }

    /**
     * What is wrong with the names in a .env, or null: a name used twice (whatever its case), not written in
     * capitals, or a SERVER_KIT_ name that server-kit doesn't have (it would do nothing, and nobody would know).
     * Only names and line numbers are told, never a value (a line may hold a password).
     *
     * @param  (callable(): list<string>)|null  $checks  the names of the health checks, asked only when there is an excuse;
     *                                                   null: not known, so an excuse for any is fine
     */
    public static function keyProblems(string $content, ?callable $checks = null, string $file = '.env'): ?string
    {
        $lines = [];
        $problems = [];
        $known = null;
        foreach (preg_split('/\R/', $content) ?: [] as $i => $line) {
            if (! preg_match('/^\s*(?:export\s+)?(SERVER_KIT_[A-Za-z0-9_.-]*|[A-Za-z_][A-Za-z0-9_.]*)\s*=/i', $line, $m)) {
                continue;
            }
            $key = strtoupper($m[1]);
            $lines[$key][] = $i + 1;
            if ($m[1] !== $key) {
                $problems[] = "{$m[1]} (line ".($i + 1).") is not in capitals: write it as {$key}.";
            }
            if (str_starts_with($key, 'SERVER_KIT_')) {
                $known ??= $checks !== null && preg_match('/SERVER_KIT_\w*_?EX/i', $content) ? $checks() : [];
                if (($problem = self::nameProblem($key, $known, $checks !== null)) !== null) {
                    $problems[] = "{$key} (line ".($i + 1)."){$problem}";
                }
            }
        }
        foreach ($lines as $key => $at) {
            if (count($at) > 1) {
                $last = array_pop($at);
                $problems[] = "{$key} is on lines ".implode(', ', $at)." and {$last}: only one counts, so remove the one you don't want.";
            }
        }

        return $problems === [] ? null : "{$file} has names that need fixing (edit the file, then run this again):\n  ".implode("\n  ", $problems);
    }

    /**
     * Why a SERVER_KIT_ name is none of server-kit's, or null.
     *
     * @param  list<string>  $checks
     */
    private static function nameProblem(string $key, array $checks, bool $checksKnown): ?string
    {
        $rest = substr($key, strlen('SERVER_KIT_'));
        [$n, $name] = preg_match('/^(\d+|ALL)_(.*)$/', $rest, $m) ? [$m[1], $m[2]] : ['', $rest];
        $excuses = [];
        foreach ($checks as $check) {
            foreach (['', ...array_map(fn ($part) => "_{$part}", Excuse::PARTS)] as $part) {
                $excuses[] = Excuse::key($check).$part;
            }
        }
        $isExcuse = $n !== '' && str_starts_with($name, 'EXCUSE_') && strlen($name) > strlen('EXCUSE_');
        $right = match (true) {
            $isExcuse => ! $checksKnown || in_array($name, $excuses, true),
            $n === '' => in_array($name, ServerList::SHARED, true),
            default => $n !== 'ALL' && in_array($name, ServerList::KEYS, true),
        };
        if ($right) {
            return null;
        }

        if ($n !== '' && $n !== 'ALL' && isset(ServerList::REMOVED[$name])) {
            return ' '.str_replace('{n}', $n, ServerList::REMOVED[$name]);
        }

        $server = array_values(array_diff(ServerList::KEYS, ServerList::OLD));
        $names = array_map(fn ($k) => "SERVER_KIT_{$k}", ServerList::SHARED);
        $one = $n === '' || $n === 'ALL' ? '1' : $n;
        array_push($names, ...array_map(fn ($k) => "SERVER_KIT_{$one}_{$k}", $server));
        array_push($names, ...array_map(fn ($k) => 'SERVER_KIT_'.($n === '' ? '1' : $n)."_{$k}", $excuses));
        $best = null;
        $distance = strlen($name) > 12 ? 4 : 3;   // one or two letters off (three in a long name)
        foreach ($names as $candidate) {
            if (($d = levenshtein($key, $candidate)) < $distance) {
                [$best, $distance] = [$candidate, $d];
            }
        }
        $wrong = $isExcuse
            ? ': there is no check called '.strtolower(str_replace('_', '-', (string) preg_replace('/_('.implode('|', Excuse::PARTS).')$/', '', substr($name, 7)))).'.'
            : ' is not a server-kit name.';
        sort($checks);

        return $wrong.($best !== null ? " Did you mean {$best}?" : match (true) {
            $isExcuse => ' The checks: '.implode(', ', $checks).'.',
            $n === 'ALL' => ' SERVER_KIT_ALL_ is only for excuses: SERVER_KIT_ALL_EXCUSE_ and a check.',
            $n !== '' => " After SERVER_KIT_{$n}_ comes one of: ".implode(', ', $server).', or EXCUSE_ and a check.',
            default => ' It is one of: '.implode(', ', array_map(fn ($k) => "SERVER_KIT_{$k}", ServerList::SHARED)).', or a server\'s, with its number: SERVER_KIT_1_HOST.',
        });
    }

    /** The names of every health check, server-kit's and those config/server-kit.php adds. @return list<string> */
    public static function checkNames(): array
    {
        $names = [];
        foreach (array_unique(array_merge(...array_values((array) config('server-kit.check_lists', [])), ...[(array) config('server-kit.checks.add', [])])) as $class) {
            try {
                $names[] = class_exists((string) $class) ? app($class)->name() : '';
            } catch (\Throwable) {
                // health tells what is wrong with it
            }
        }

        return array_values(array_unique(array_filter($names)));
    }

    /** The .env a server's lines are in: its own folder's when SERVER_KIT_PROJECTS listed it, else this one's. */
    public static function pathFor(Container $app, Server $server): string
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
        $content = str_replace(self::OLD_NOTICES, self::NOTICE, $content);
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
     * Set the user of several entries, each in the .env that has its lines. Nothing is written.
     *
     * @param  list<Server>  $servers
     * @param  array<string, string>  $files  .env files already changed: path => text
     * @return array<string, string> path => text
     */
    public static function withUser(Container $app, array $servers, string $user, array $files = []): array
    {
        foreach ($servers as $server) {
            $file = self::pathFor($app, $server);
            $text = $files[$file] ?? (is_readable($file) ? (string) file_get_contents($file) : '');
            $files[$file] = self::setServerUser($text, $server->name, $user) ?? $text;
        }

        return $files;
    }

    /**
     * Set SERVER_KIT_n_{KEY} for the server named $server (replaced, or added
     * after that server's last line). Null if no ALIAS line names that server.
     */
    public static function setServerValue(string $content, string $server, string $key, string $value): ?string
    {
        $n = self::index($content, $server);

        return $n === null ? null : self::tidy(self::set($content, $n, $key, $value));
    }

    /** Take the server's SERVER_KIT_n_{KEY} line out. Null if no ALIAS line names that server. */
    public static function removeServerValue(string $content, string $server, string $key): ?string
    {
        $n = self::index($content, $server);

        return $n === null ? null : (string) preg_replace("/^SERVER_KIT_{$n}_{$key}=.*(?:\R|\z)/m", '', $content);
    }

    /** Whether the server's SERVER_KIT_n_{KEY} line exists, even with an empty value. */
    public static function hasServerValue(string $content, string $server, string $key): bool
    {
        $n = self::index($content, $server);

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

    /** serverIndex, or ALL for every server (no server can be called all). */
    private static function index(string $content, string $server): int|string|null
    {
        return $server === 'all' ? 'ALL' : self::serverIndex($content, $server);
    }

    private static function set(string $content, int|string $n, string $key, string $value): string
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
        if ($m[0] === []) {   // the first SERVER_KIT_ALL_ line: after the settings for all servers, which tidy puts there
            $content = self::tidy($content);
            preg_match_all('/^SERVER_KIT_[A-Z][A-Z0-9_]*=.*$/m', $content, $m, PREG_OFFSET_CAPTURE);
        }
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
