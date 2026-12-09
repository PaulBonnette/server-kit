<?php

namespace PaulBonnette\ServerKit\Firewall;

/**
 * The ufw commands that turn a server's firewall into the configured one, in
 * two phases (adding rules renumbers the existing ones, so removals are
 * planned from a fresh `ufw status numbered` after the additions):
 *   1. additions(): defaults, every missing allow rule, then switch ufw on
 *   2. removals():  delete rules that aren't in the config (strict mode)
 */
final class FirewallPlan
{
    /**
     * @param  list<string>  $commands  shell commands (each uses `asroot ufw`)
     * @param  list<string>  $summary  what changes, for people
     */
    public function __construct(
        public readonly array $commands,
        public readonly array $summary,
    ) {}

    /** @param  string  $numbered  output of `ufw status numbered` ('' if ufw has no rules yet) */
    public static function additions(FirewallPolicy $policy, string $numbered): self
    {
        $have = [];
        foreach (UfwStatus::numbered($numbered) as $rules) {
            foreach ($rules as $rule) {
                $have[$rule->key()] = true;
            }
        }

        $commands = [
            'asroot ufw default '.escapeshellarg($policy->defaultIncoming).' incoming >/dev/null',
            'asroot ufw default allow outgoing >/dev/null',
        ];
        $summary = [];

        foreach ($policy->rules as $rule) {
            if (isset($have[$rule->key()])) {
                continue;
            }
            $from = $rule->source === 'any' ? 'any' : escapeshellarg($rule->source);
            $comment = $rule->comment !== '' ? ' comment '.escapeshellarg(substr($rule->comment, 0, 60)) : '';
            $commands[] = "asroot ufw allow proto {$rule->proto} from {$from} to any port ".escapeshellarg($rule->port).$comment.' >/dev/null';
            $summary[] = "allow {$rule->portKey()} from ".($rule->source === 'any' ? 'anywhere' : $rule->source);
        }

        $commands[] = 'asroot ufw --force enable >/dev/null';

        return new self($commands, $summary);
    }

    /**
     * Every configured rule, for people: '+' for one additions() adds, '✓' for one the
     * server has already. The SSH rule that lets this connection in says so.
     *
     * @param  string  $numbered  output of `ufw status numbered`
     * @return list<string>
     */
    public static function overview(FirewallPolicy $policy, string $numbered, string $client = '', int $sshPort = 22): array
    {
        $have = [];
        foreach (UfwStatus::numbered($numbered) as $rules) {
            foreach ($rules as $rule) {
                $have[$rule->key()] = true;
            }
        }

        $lines = [];
        foreach ($policy->rules as $rule) {
            $notes = [];
            if ($client !== '' && self::letsIn($rule, $client, $sshPort)) {
                $notes[] = $rule->source === $client ? 'your connection' : "includes your connection, {$client}";
            }
            $there = isset($have[$rule->key()]);
            if ($there) {
                $notes[] = 'already added';
            }
            $lines[] = ($there ? '✓' : '+')." allow {$rule->portKey()} from ".($rule->source === 'any' ? 'anywhere' : $rule->source)
                .($notes !== [] ? ' ('.implode(', ', $notes).')' : '');
        }

        return $lines;
    }

    private static function letsIn(UfwRule $rule, string $client, int $port): bool
    {
        [$from, $to] = array_pad(explode(':', $rule->port, 2), 2, null);

        return $rule->proto === 'tcp' && $port >= (int) $from && $port <= (int) ($to ?? $from)
            && ($rule->source === 'any' || FirewallPolicy::inRange($client, $rule->source));
    }

    /** @param  string  $numbered  output of `ufw status numbered`, taken after additions() ran */
    public static function removals(FirewallPolicy $policy, string $numbered): self
    {
        if (! $policy->strict) {
            return new self([], []);
        }

        $expected = [];
        foreach ($policy->rules as $rule) {
            $expected[$rule->key()] = true;
        }

        $current = UfwStatus::numbered($numbered);
        krsort($current);   // highest number first, so the remaining numbers stay valid

        // ufw keeps an IPv4 and an IPv6 copy of most rules: say which is which.
        preg_match_all('/^\[\s*(\d+)\]\s*(.+)$/m', $numbered, $lines, PREG_SET_ORDER);
        $v6 = [];
        foreach ($lines as $line) {
            $v6[(int) $line[1]] = str_contains($line[2], '(v6)');
        }
        $both = count(array_unique($v6)) > 1;

        $commands = [];
        $summary = [];
        foreach ($current as $number => $rules) {
            $unexpected = array_filter($rules, fn (UfwRule $r) => ! isset($expected[$r->key()]));
            if ($unexpected !== [] && count($unexpected) === count($rules)) {
                $commands[] = "asroot ufw --force delete {$number} >/dev/null";
                $summary[] = implode(', ', array_map(
                    fn (UfwRule $r) => "{$r->portKey()} from ".($r->source === 'any' ? 'anywhere' : $r->source),
                    $rules,
                )).($both ? (($v6[$number] ?? false) ? ' (IPv6)' : ' (IPv4)') : '');
            }
        }

        return new self($commands, array_reverse($summary));
    }
}
