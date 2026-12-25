<?php

namespace PaulBonnette\ServerKit\Stats;

use DateTimeImmutable;

/**
 * The daily summaries (one per day, from resources/daily-stats.py) grouped by
 * week (Monday to Sunday) or month, with the change in visitors a day from the
 * period before: per day, so a period with only some of its days compares fairly.
 * A period's visitors are its days' visitors added up: someone who comes on
 * three days counts three times.
 */
final class Trend
{
    /** @return list<array<string, mixed>> one line of the summary file each, oldest first */
    public static function parse(string $jsonl): array
    {
        $days = [];
        foreach (preg_split('/\R/', $jsonl) as $line) {
            $day = json_decode($line, true);
            if (is_array($day) && isset($day['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $day['date'])) {
                $days[$day['date']] = $day;
            }
        }
        ksort($days);

        return array_values($days);
    }

    /**
     * @param  list<array<string, mixed>>  $days
     * @return list<array{period: string, days: int, visitors: int, page_views: int, requests: int, bytes: int, not_found: int, bot_requests: int, attacks: ?int, per_day: float, change: ?float, attack_paths: array<string, int>, pages: array<string, int>, referrers: array<string, int>}>
     */
    public static function periods(array $days, string $by = 'week'): array
    {
        $periods = [];
        foreach ($days as $day) {
            $date = new DateTimeImmutable($day['date']);
            $key = $by === 'month' ? $date->format('Y-m') : $date->modify('-'.((int) $date->format('N') - 1).' days')->format('Y-m-d');
            $p = $periods[$key] ??= ['period' => $key, 'days' => 0, 'visitors' => 0, 'page_views' => 0, 'requests' => 0, 'bytes' => 0,
                'not_found' => 0, 'bot_requests' => 0, 'per_day' => 0.0, 'change' => null, 'attacks' => null, 'attack_paths' => [], 'pages' => [], 'referrers' => []];
            $p['days']++;
            foreach (['visitors', 'page_views', 'requests', 'bytes', 'not_found', 'bot_requests'] as $field) {
                $p[$field] += (int) ($day[$field] ?? 0);
            }
            if (isset($day['attacks'])) {   // days from before server-kit counted them have none
                $p['attacks'] = (int) $p['attacks'] + (int) $day['attacks'];
            }
            foreach (['pages', 'referrers', 'attack_paths'] as $list) {
                foreach ((array) ($day[$list] ?? []) as [$name, $count]) {
                    $p[$list][$name] = ($p[$list][$name] ?? 0) + (int) $count;
                }
            }
            $periods[$key] = $p;
        }
        ksort($periods);

        $out = [];
        $before = null;
        foreach ($periods as $p) {
            $p['per_day'] = $p['visitors'] / $p['days'];
            $p['change'] = $before !== null && $before > 0 ? ($p['per_day'] - $before) / $before * 100 : null;
            arsort($p['pages']);
            arsort($p['referrers']);
            arsort($p['attack_paths']);
            $out[] = $p;
            $before = $p['per_day'];
        }

        return $out;
    }

    public static function bytes(int $bytes): string
    {
        foreach (['GB' => 1e9, 'MB' => 1e6, 'KB' => 1e3] as $unit => $size) {
            if ($bytes >= $size) {
                return round($bytes / $size, 1).' '.$unit;
            }
        }

        return "{$bytes} B";
    }
}
