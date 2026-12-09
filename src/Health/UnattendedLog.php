<?php

namespace PaulBonnette\ServerKit\Health;

use DateTimeImmutable;

/**
 * What each unattended-upgrades run did, from its log. A run starts with
 * "Starting unattended upgrades script" and ends with what it found:
 * everything installed, nothing to install, packages kept back, or an error.
 * A run with no ending was cut short (or is still running).
 *
 * The log can only be read by root and the adm group, so it's read with sudo.
 */
final class UnattendedLog
{
    public const FILE = '/var/log/unattended-upgrades/unattended-upgrades.log';

    /**
     * @param  list<array{start: int, result: ?string, kept: list<string>, upgraded: list<string>, errors: list<string>}>  $runs  oldest first
     */
    private function __construct(public readonly array $runs) {}

    /** Shell lines for a check's command: the log's telling lines, prefixed 'uu|', and the time zone it's written in. */
    public static function command(): string
    {
        $file = self::FILE;

        return <<<SH
        echo "uutz=\$(date +%z)"
        asroot tail -n 3000 {$file} 2>/dev/null | grep -E 'Starting unattended upgrades script|All upgrades installed|No packages found that can be upgraded|Packages that are kept back|Packages that will be upgraded|ERROR|Installing the upgrades failed' | tail -n 80 | sed 's/^/uu|/' || true
        SH;
    }

    public static function fromOutput(Output $output): self
    {
        $tz = $output->pairs()['uutz'] ?? '+0000';
        $runs = [];
        $run = null;
        foreach ($output->lines() as $line) {
            if (! str_starts_with($line, 'uu|') || ! preg_match('/^uu\|(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\S*\s+(\w+)\s+(.*)$/', $line, $m)) {
                continue;
            }
            [, $time, $level, $message] = $m;
            if (str_contains($message, 'Starting unattended upgrades script')) {
                if ($run !== null) {
                    $runs[] = $run;
                }
                $at = DateTimeImmutable::createFromFormat('Y-m-d H:i:s O', "{$time} {$tz}");
                $run = ['start' => $at ? $at->getTimestamp() : 0, 'result' => null, 'kept' => [], 'upgraded' => [], 'errors' => []];

                continue;
            }
            if ($run === null) {
                continue;   // the tail began in the middle of a run
            }
            if (strtoupper($level) === 'ERROR' || str_contains($message, 'Installing the upgrades failed')) {
                $run['errors'][] = $message;
                $run['result'] = 'error';
            } elseif (preg_match('/^Packages that are kept back:\s*(.*)$/', $message, $k)) {
                $run['kept'] = preg_split('/\s+/', trim($k[1]), -1, PREG_SPLIT_NO_EMPTY);
                if ($run['kept'] !== [] && $run['result'] !== 'error') {
                    $run['result'] = 'kept';
                }
            } elseif (preg_match('/^Packages that will be upgraded:\s*(.*)$/', $message, $u)) {
                $run['upgraded'] = preg_split('/\s+/', trim($u[1]), -1, PREG_SPLIT_NO_EMPTY);
            } elseif (str_contains($message, 'All upgrades installed')) {
                $run['result'] ??= 'installed';
            } elseif (str_contains($message, 'No packages found that can be upgraded')) {
                $run['result'] ??= 'nothing';
            }
        }
        if ($run !== null) {
            $runs[] = $run;
        }

        return new self($runs);
    }

    /** The latest run that got to the end (whatever it found), or null. */
    public function lastFinished(): ?array
    {
        foreach (array_reverse($this->runs) as $run) {
            if ($run['result'] !== null) {
                return $run;
            }
        }

        return null;
    }

    /** What a finished run found, for people. */
    public static function describe(array $run): string
    {
        return match ($run['result']) {
            'nothing' => 'nothing to install',
            'installed' => match (count($run['upgraded'])) {
                0 => 'installed the updates',
                1 => 'installed 1 update',
                default => 'installed '.count($run['upgraded']).' updates',
            },
            'kept' => 'kept back '.implode(', ', $run['kept']),
            'error' => 'failed: '.substr((string) ($run['errors'][0] ?? 'see its log'), 0, 120),
            default => "didn't finish",
        };
    }
}
