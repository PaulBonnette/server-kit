<?php

namespace PaulBonnette\ServerKit\Deploy;

/**
 * What a server's deploys were, as read by DeployScripts::history(): the commit it runs now, and one line
 * per deploy or rollback (when, commit, which migrations that deploy ran, what it was).
 * Decides where `composer server rollback` goes back to.
 */
final class History
{
    /**
     * @param  list<array{time: int, commit: string, kind: string, migrations: list<string>, subject: string}>  $deploys  oldest first
     */
    public function __construct(
        public readonly string $layout,
        public readonly string $head,
        public readonly string $branch,
        public readonly int $dirty,
        public readonly array $deploys,
    ) {}

    public static function parse(string $output): self
    {
        $p = ['layout' => 'none', 'head' => '', 'branch' => '', 'dirty' => '0'];
        $deploys = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (str_starts_with($line, 'deploy=')) {
                $f = explode('|', substr($line, 7), 5) + [null, null, null, null, null];
                if (ctype_digit((string) $f[0]) && preg_match('/^[0-9a-f]{40}$/', (string) $f[1])) {
                    $deploys[] = [
                        'time' => (int) $f[0],
                        'commit' => (string) $f[1],
                        'kind' => $f[2] === 'rollback' ? 'rollback' : 'deploy',
                        'migrations' => ($f[3] === null || $f[3] === '-' || $f[3] === '') ? [] : array_values(array_filter(explode(',', (string) $f[3]))),
                        'subject' => trim((string) $f[4]),
                    ];
                }
            } elseif (preg_match('/^(layout|head|branch|dirty)=(.*)$/', $line, $m)) {
                $p[$m[1]] = trim($m[2]);
            }
        }

        return new self($p['layout'], $p['head'], $p['branch'], (int) $p['dirty'], $deploys);
    }

    /**
     * The deploy to go back to: with $to (a commit or its first 7+ characters), that one if it is a known deploy;
     * without, the deploy before the one the server is at (before the latest time it was deployed at its
     * current commit, so that rolling back twice goes further back, not forward again).
     *
     * @return array{time: int, commit: string, kind: string, migrations: list<string>, subject: string}|null
     */
    public function target(?string $to = null): ?array
    {
        $deploys = array_values(array_filter($this->deploys, fn ($d) => $d['kind'] === 'deploy'));
        if ($to !== null && $to !== '') {
            if (! preg_match('/^[0-9a-f]{7,40}$/', strtolower($to))) {
                return null;
            }
            $found = array_values(array_filter($deploys, fn ($d) => str_starts_with($d['commit'], strtolower($to))));

            return $found === [] ? null : end($found);
        }

        $at = count($deploys);
        foreach ($deploys as $i => $d) {
            if ($d['commit'] === $this->head) {
                $at = $i;
            }
        }
        for ($j = $at - 1; $j >= 0; $j--) {
            if ($deploys[$j]['commit'] !== $this->head) {
                return $deploys[$j];
            }
        }

        return null;
    }

    /**
     * Migrations run by the deploys after $commit's (the last time it was deployed): the code goes back, these don't.
     *
     * @return list<string>
     */
    public function migrationsAfter(string $commit): array
    {
        $from = null;
        foreach ($this->deploys as $i => $d) {
            if ($d['commit'] === $commit) {
                $from = $i;
            }
        }
        $migrations = [];
        foreach ($this->deploys as $i => $d) {
            if ($from !== null && $i > $from) {
                array_push($migrations, ...$d['migrations']);
            }
        }

        return array_values(array_unique($migrations));
    }
}
