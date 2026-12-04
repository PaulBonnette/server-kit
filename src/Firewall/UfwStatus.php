<?php

namespace PaulBonnette\ServerKit\Firewall;

/**
 * Parses `ufw status verbose`.
 */
final class UfwStatus
{
    /** @param  list<UfwRule>  $rules  allow rules only */
    public function __construct(
        public readonly bool $active,
        public readonly ?string $defaultIncoming,
        public readonly array $rules,
    ) {}

    public static function parse(string $output): self
    {
        $active = (bool) preg_match('/^Status:\s*active/mi', $output);

        $default = null;
        if (preg_match('/^Default:\s*(\w+)\s*\(incoming\)/mi', $output, $m)) {
            $default = strtolower($m[1]);
        }

        $rules = [];
        $inTable = false;
        foreach (preg_split('/\R/', $output) as $line) {
            if (preg_match('/^-{2,}/', trim($line))) {
                $inTable = true;

                continue;
            }
            if (! $inTable || trim($line) === '') {
                continue;
            }

            foreach (self::parseLine($line) as $rule) {
                $rules[$rule->key()] = $rule;
            }
        }

        return new self($active, $default, array_values($rules));
    }

    /**
     * Parse `ufw status numbered`: rule number => the allow rules on that line.
     *
     * @return array<int, list<UfwRule>>
     */
    public static function numbered(string $output): array
    {
        $rules = [];
        foreach (preg_split('/\R/', $output) as $line) {
            if (preg_match('/^\[\s*(\d+)\]\s*(.+)$/', $line, $m)) {
                $parsed = self::parseLine($m[2]);
                if ($parsed !== []) {
                    $rules[(int) $m[1]] = $parsed;
                }
            }
        }

        return $rules;
    }

    /**
     * Who can reach this TCP port now, from `ufw status numbered`: ['any'] when
     * the firewall is off or a rule lets everyone in, [] when nobody can.
     *
     * @return list<string>
     */
    public static function reachableFrom(string $numbered, int $port): array
    {
        if (! preg_match('/^Status:\s*active/mi', $numbered)) {
            return ['any'];
        }

        $sources = [];
        foreach (self::numbered($numbered) as $rules) {
            foreach ($rules as $rule) {
                [$from, $to] = array_pad(explode(':', $rule->port, 2), 2, null);
                $ssh = $rule->proto === 'app'
                    ? strcasecmp($rule->port, 'OpenSSH') === 0 && $port === 22
                    : $rule->proto === 'tcp' && ctype_digit((string) $from) && $port >= (int) $from && $port <= (int) ($to ?? $from);
                if ($ssh) {
                    $sources[] = $rule->source;
                }
            }
        }

        return in_array('any', $sources, true) ? ['any'] : array_values(array_unique($sources));
    }

    /** @return list<UfwRule> */
    private static function parseLine(string $line): array
    {
        $comment = '';
        if (($hash = strpos($line, '#')) !== false) {
            $comment = trim(substr($line, $hash + 1));
            $line = substr($line, 0, $hash);
        }

        // Columns are separated by 2+ spaces: To | Action | From
        $cols = preg_split('/\s{2,}/', trim($line));
        if (count($cols) < 3) {
            return [];
        }
        [$to, $action, $from] = $cols;

        $action = strtoupper($action);
        if (! str_starts_with($action, 'ALLOW') && ! str_starts_with($action, 'LIMIT')) {
            return [];
        }
        if (str_contains($action, 'OUT') || str_contains($action, 'FWD')) {
            return [];
        }

        $to = trim(str_replace('(v6)', '', $to));
        $from = trim(str_replace('(v6)', '', $from));

        // "22/tcp", "22", "6001:6002/tcp", "Nginx Full" (app profiles are not resolved)
        if (! preg_match('/^(\d+(?::\d+)?)(?:\/(tcp|udp))?(?:\s+on\s+\S+)?$/i', $to, $m)) {
            return [new UfwRule($to, 'app', self::normaliseSource($from), $comment)];
        }

        $protos = isset($m[2]) && $m[2] !== '' ? [strtolower($m[2])] : ['tcp', 'udp'];
        $source = self::normaliseSource($from);

        return array_map(fn ($p) => new UfwRule($m[1], $p, $source, $comment), $protos);
    }

    public static function normaliseSource(string $source): string
    {
        $source = trim($source);

        return match (strtolower($source)) {
            'anywhere', 'any', '0.0.0.0/0', '::/0', '' => 'any',
            default => $source,
        };
    }
}
