<?php

namespace PaulBonnette\ServerKit\Health;

/**
 * Why a check that doesn't pass is all right on this server, in .env:
 *   SERVER_KIT_1_EXCUSE_SITEMAP="note since 2026-12-26 until 2027-03-01: done elsewhere"
 * warning makes a failure a warning; note makes a failure or warning a note, which is no problem but is always shown,
 * with the reason: a reason can stop being true. Without a reason, or after its last day, the excuse is ignored and
 * health says so. The check itself still runs. Written by composer server excuse.
 */
final class Excuse
{
    /** Checks made of several parts, where a new problem must not go unnoticed: a warning at least. */
    public const ONLY_WARNING = ['leaks'];

    /** @param  ?string  $problem  why it is ignored, or null when it counts */
    private function __construct(
        public readonly ?Status $as,
        public readonly string $reason,
        public readonly ?string $since,
        public readonly ?string $until,
        public readonly ?string $problem,
    ) {}

    /** From what .env says; $today is a date (2026-12-26). */
    public static function parse(string $text, ?string $today = null, string $check = ''): self
    {
        $text = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $text));
        $date = '(\d{4}-\d{2}-\d{2})';
        if (preg_match("/^(note|warning|warn)\\b(?: since {$date})?(?: until {$date})? ?(?::(.*))?$/iu", $text, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return new self(null, '', null, null, $text === '' ? 'it has no reason' : 'it must start with note: or warning:, then the reason');
        }
        $as = strtolower((string) $m[1]) === 'note' ? Status::Note : Status::Warn;
        $reason = trim((string) ($m[4] ?? ''));
        [$since, $until] = [$m[2] ?? null, $m[3] ?? null];
        $problem = match (true) {
            ! self::isReason($reason) => 'it has no reason',
            $as === Status::Note && in_array($check, self::ONLY_WARNING, true) => "{$check} can only become a warning",
            $until !== null && ! self::isDate($until) => "{$until} is not a date",
            $until !== null && $until < ($today ?? date('Y-m-d')) => "it ended on {$until}",
            default => null,
        };

        return new self($as, $reason, $since, $until, $problem);
    }

    /** What goes into .env, without the quotes. */
    public static function text(Status $as, string $reason, string $since, ?string $until = null): string
    {
        return ($as === Status::Note ? 'note' : 'warning')." since {$since}".($until === null ? '' : " until {$until}").': '
            .trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $reason));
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
        return $this->problem === null && $this->as !== null && in_array($status, [Status::Fail, Status::Warn], true) ? $this->as : $status;
    }

    /** @return array{as: ?string, reason: string, since: ?string, until: ?string, ignored: ?string} */
    public function toArray(): array
    {
        return ['as' => $this->as?->value, 'reason' => $this->reason, 'since' => $this->since, 'until' => $this->until, 'ignored' => $this->problem];
    }
}
