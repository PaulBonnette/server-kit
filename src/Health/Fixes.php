<?php

namespace PaulBonnette\ServerKit\Health;

/**
 * Which server-kit commands put a report's problems right, read from the advice each
 * check gives: `composer server fix` runs exactly what health told you to run.
 */
final class Fixes
{
    /** The commands fix runs, in the order they should run: the login first, then the server, then the app. */
    public const ORDER = ['user', 'setup:base', 'setup:app', 'setup:firewall', 'setup', 'deploy', 'env', 'cache', 'alerts', 'hooks'];

    /** Which part of setup puts a check right. A check not listed here gets all of setup, which asks about each part. */
    private const SECTIONS = [
        'fail2ban' => 'base', 'auto-updates' => 'base', 'time' => 'base',
        'admin' => 'app', 'app-user' => 'app', 'caddy' => 'app', 'composer' => 'app', 'node' => 'app', 'php' => 'app',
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
            if (preg_match(self::BY_HAND_FIRST, $line) || ! preg_match_all('/composer server (user|setup|deploy|env|cache|alerts|hooks install)(?![\w-])/', $line, $found)) {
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
