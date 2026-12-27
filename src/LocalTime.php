<?php

namespace PaulBonnette\ServerKit;

use DateTimeZone;
use Illuminate\Support\Carbon;

/**
 * Dates and times as the person at this computer reads them. A Laravel project's own time zone is UTC unless it
 * says otherwise, so date() and now() would say tomorrow on an evening in New York: every date shown, and the day
 * an excuse ends, comes from here instead.
 */
final class LocalTime
{
    public static function now(): Carbon
    {
        return Carbon::now(self::zone());
    }

    /** date(), on this computer's clock. */
    public static function date(string $format, ?int $time = null): string
    {
        return ($time === null ? self::now() : Carbon::createFromTimestamp($time, self::zone()))->format($format);
    }

    /** This computer's time zone: TZ, else what the system is set to, else the project's (Windows says neither). */
    public static function zone(string $link = '/etc/localtime', string $file = '/etc/timezone'): DateTimeZone
    {
        $linked = is_link($link) ? (string) realpath($link) : '';
        $names = [
            ltrim((string) getenv('TZ'), ':'),
            preg_match('~/zoneinfo[^/]*/(?:posix/|right/)?(.+)$~', $linked, $m) ? $m[1] : '',
            is_readable($file) ? trim((string) file_get_contents($file)) : '',
        ];
        foreach (array_filter($names) as $name) {
            try {
                return new DateTimeZone($name);
            } catch (\Exception) {
                // not a name PHP knows: the next one
            }
        }

        return new DateTimeZone(date_default_timezone_get());
    }
}
