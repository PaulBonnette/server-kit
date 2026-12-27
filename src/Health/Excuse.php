<?php

namespace PaulBonnette\ServerKit\Health;

use PaulBonnette\ServerKit\LocalTime;

/**
 * Why a check that doesn't pass is all right on this server, in .env (written by composer server excuse):
 *   SERVER_KIT_1_EXCUSE_SITEMAP="new site in March"      the reason: without one there is no excuse
 *   SERVER_KIT_1_EXCUSE_SITEMAP_AS=warning               only to make a failure a warning; left out: excused, no problem
 *   SERVER_KIT_1_EXCUSE_SITEMAP_SINCE=2026-12-26         only information
 *   SERVER_KIT_1_EXCUSE_SITEMAP_UNTIL=2027-01-26         the last day it counts; left out, or forever: no end
 * SERVER_KIT_ALL_EXCUSE_SITEMAP is for every server in that .env; a server's own comes first.
 * The check still runs, and health always shows what it found and the reason: a reason can stop being true.
 */
final class Excuse
{
    /** Checks made of several parts, where a new problem must not go unnoticed: a warning at least. */
    public const ONLY_WARNING = ['leaked-secrets'];

    /** The lines after the reason's own. No check's name may end like one of them (HealthRunner). */
    public const PARTS = ['AS', 'SINCE', 'UNTIL'];

    /** What --until and .env call no end date (never: the word 0.1 used). */
    public const FOREVER = ['forever', 'never'];

    /** @param  ?string  $problem  why it is ignored, or null when it counts */
    private function __construct(
        public readonly Status $as,
        public readonly string $reason,
        public readonly ?string $since,
        public readonly ?string $until,
        public readonly ?string $problem,
        public readonly ?string $key,       // the .env line the problem is in
        public readonly bool $ended,        // it did count, until its last day
        public readonly bool $all,          // for every server
    ) {}

    /**
     * From what .env says; $today is a date (2026-12-26).
     *
     * @param  array{reason?: string, as?: string, since?: string, until?: string, key?: string, all?: string}  $env
     */
    public static function from(array $env, string $check = '', ?string $today = null): self
    {
        $said = array_map(self::clean(...), $env) + ['reason' => '', 'as' => '', 'since' => '', 'until' => '', 'key' => self::key($check)];
        $as = strtolower($said['as']);
        $said['until'] = in_array(strtolower($said['until']), self::FOREVER, true) ? '' : $said['until'];
        $onlyWarning = in_array($check, self::ONLY_WARNING, true);
        [$problem, $line] = match (true) {
            ! self::isReason($said['reason']) => ['the reason is missing', ''],
            ! in_array($as, ['', 'excused', 'warning'], true) => ['say excused or warning', '_AS'],
            $as === 'excused' && $onlyWarning => ["{$check} can only become a warning", '_AS'],
            $said['until'] !== '' && ! self::isDate($said['until']) => ["{$said['until']} is not a date", '_UNTIL'],
            default => [null, null],
        };
        $ended = $problem === null && $said['until'] !== '' && $said['until'] < ($today ?? LocalTime::date('Y-m-d'));

        return new self(
            $as === 'warning' || $onlyWarning ? Status::Warn : Status::Excused,
            $said['reason'],
            self::isDate($said['since']) ? $said['since'] : null,
            $said['until'] === '' ? null : $said['until'],
            $ended ? "it ended on {$said['until']}" : $problem,
            $problem === null ? null : $said['key'].$line,
            $ended,
            isset($env['all']),
        );
    }

    /** One line, without control characters. */
    public static function clean(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $text));
    }

    /** Words, not only dots, dashes or spaces. */
    public static function isReason(string $reason): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', $reason) === 1;
    }

    public static function isDate(string $date): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** sitemap → EXCUSE_SITEMAP, login-alerts → EXCUSE_LOGIN_ALERTS: the name after SERVER_KIT_n_. */
    public static function key(string $check): string
    {
        return 'EXCUSE_'.strtoupper(str_replace('-', '_', $check));
    }

    /** The status of a check with this excuse. */
    public function status(Status $status): Status
    {
        return $this->problem === null && in_array($status, [Status::Fail, Status::Warn], true) ? $this->as : $status;
    }

    /** @return array{all: bool, as: string, reason: string, since: ?string, until: ?string, ignored: ?string} */
    public function toArray(): array
    {
        return ['all' => $this->all, 'as' => $this->as === Status::Warn ? 'warning' : 'excused', 'reason' => $this->reason, 'since' => $this->since, 'until' => $this->until, 'ignored' => $this->problem];
    }
}
