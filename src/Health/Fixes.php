<?php

namespace PaulBonnette\ServerKit\Health;

/**
 * Which server-kit commands put a report's problems right, read from the advice each
 * check gives: `composer server fix` runs exactly what health told you to run.
 */
final class Fixes
{
    /** The commands fix runs, in the order they should run: the login first, then the server, then the app. */
    public const ORDER = [
        'user', 'backup-key', 'app-keys', 'setup:base', 'setup:app', 'setup:firewall', 'setup', 'deploy', 'backups', 'restore-test', 'env-set', 'env', 'cache',
        'env-copies', 'gitignore', 'env-mode', 'app-key', 'restart', 'alerts', 'hooks', 'updates', 'reboot',   // updates and reboot last
    ];

    /** Which part of setup puts a check right. A check not listed here gets all of setup, which asks about each part. */
    private const SECTIONS = [
        'fail2ban' => 'base', 'auto-updates' => 'base', 'time' => 'base',
        'admin' => 'app', 'app-user' => 'app', 'caddy' => 'app', 'nginx' => 'app', 'dns-token' => 'app', 'basic-auth' => 'app', 'software' => 'app', 'apt-packages' => 'app', 'composer' => 'app', 'node' => 'app', 'php' => 'app',
        'python' => 'app', 'queue' => 'app', 'storage' => 'app',
        'firewall' => 'firewall',
    ];

    /** Advice that starts like this needs something done by hand first, so running the command alone won't help. */
    private const BY_HAND_FIRST = '/^(Then|Add|Why|See|Remove|Move|Check)\b/';

    /** The fixes one problem's advice names. @return list<string> keys of ORDER */
    public static function of(string $check, Result $result): array
    {
        $fixes = [];
        foreach (explode("\n", (string) $result->hint) as $line) {
            if (preg_match(self::BY_HAND_FIRST, $line) || ! preg_match_all('/composer server (user|setup|deploy|backups|env|cache|alerts|hooks install)(?![\w-])/', $line, $found)) {
                continue;
            }
            if (str_contains($line, '--test-restore')) {
                $fixes[] = 'restore-test';

                continue;
            }
            foreach ($found[1] as $command) {
                $fixes[] = match ($command) {
                    'setup' => isset(self::SECTIONS[$check]) ? 'setup:'.self::SECTIONS[$check] : 'setup',
                    'hooks install' => 'hooks',
                    default => $command,
                };
            }
        }

        $hint = (string) $result->hint;
        foreach ([
            'env-set' => $result->env !== [],
            'restart' => $result->restart !== [],
            'updates' => $check === 'updates' && str_contains($hint, 'apt-get'),
            'reboot' => $check === 'reboot' && $hint !== '',
            'env-copies' => $check === 'env-copies' && str_contains($hint, '--check=env-copies'),
            'gitignore' => $check === 'git-secrets' && str_contains($hint, '--check=git-secrets'),
            'env-mode' => str_contains($hint, 'sudo chmod 640'),
            'app-key' => str_contains($hint, 'key:generate'),
            'app-keys' => $check === 'app-user' && str_contains($hint, 'truncate -s0'),
            'backup-key' => $check === 'access' && str_contains($hint, 'composer server key'),
        ] as $fix => $applies) {
            $applies && $fixes[] = $fix;
        }
        // Set for you, so no editor is needed; only an empty password still has to be typed.
        if ($result->env !== [] && ! str_contains($result->message, 'DB_PASSWORD')) {
            $fixes = array_diff($fixes, ['env']);
        }

        return array_values(array_unique($fixes));
    }

    /**
     * @return array{run: array<string, list<string>>, byHand: array<string, Result>}
     *         run: fix => the checks it is for, in the order to run them; byHand: the problems no command fixes.
     */
    public static function plan(ServerReport $report): array
    {
        $run = [];
        $byHand = [];
        foreach ($report->problems() as $check => $result) {
            $fixes = self::of($check, $result);
            if ($fixes === []) {
                $byHand[$check] = $result;
            }
            foreach ($fixes as $fix) {
                $run[$fix][] = $check;
            }
        }
        // All of setup covers its parts.
        if (isset($run['setup'])) {
            foreach (['setup:base', 'setup:app', 'setup:firewall'] as $part) {
                if (isset($run[$part])) {
                    $run['setup'] = [...$run['setup'], ...$run[$part]];
                    unset($run[$part]);
                }
            }
        }
        $order = array_flip(self::ORDER);
        uksort($run, fn (string $a, string $b) => $order[$a] <=> $order[$b]);

        return ['run' => $run, 'byHand' => $byHand];
    }
}
