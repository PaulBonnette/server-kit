<?php

namespace PaulBonnette\ServerKit\Deploy;

/**
 * How long each of a project's checks took the last few times, kept on this computer (not in the project, not on
 * a server), so the next run can say how long to expect. The middle of the last five runs is the estimate.
 */
final class CheckTimings
{
    private const KEEP = 5;

    public function __construct(private readonly ?string $file = null) {}

    public function path(): string
    {
        if ($this->file !== null) {
            return $this->file;
        }
        $base = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ? getenv('HOME').'/.cache' : sys_get_temp_dir());

        return $base.'/server-kit/check-times.json';
    }

    /** Seconds this command usually takes in this project, or null when it has not been timed yet. */
    public function estimate(string $project, string $command): ?int
    {
        $times = $this->all()[$this->key($project, $command)] ?? [];
        if ($times === []) {
            return null;
        }
        sort($times);

        return (int) $times[intdiv(count($times), 2)];
    }

    public function record(string $project, string $command, int $seconds): void
    {
        $all = $this->all();
        $key = $this->key($project, $command);
        $all[$key] = array_slice([...($all[$key] ?? []), max(0, $seconds)], -self::KEEP);
        $file = $this->path();
        if (! is_dir(dirname($file)) && ! @mkdir(dirname($file), 0755, true)) {
            return;   // a note for next time: never worth stopping a deploy
        }
        @file_put_contents($file, json_encode($all), LOCK_EX);
    }

    /** The checks that passed for a commit (1: PHPStan and Pint, 2: and the tests), so the same commit is not checked twice. */
    private const PASSED_KEEP = 30;

    /** @return array{level: int, at: int}|null */
    public function passed(string $project, string $commit): ?array
    {
        $entry = $this->passedAll()[$this->key($project, $commit)] ?? null;

        return is_array($entry) ? ['level' => (int) $entry['level'], 'at' => (int) $entry['at']] : null;
    }

    public function markPassed(string $project, string $commit, int $level): void
    {
        $all = $this->passedAll();
        $key = $this->key($project, $commit);
        $all[$key] = ['level' => max($level, (int) ($all[$key]['level'] ?? 0)), 'at' => time()];
        $file = dirname($this->path()).'/checks-passed.json';
        if (! is_dir(dirname($file)) && ! @mkdir(dirname($file), 0755, true)) {
            return;
        }
        @file_put_contents($file, json_encode(array_slice($all, -self::PASSED_KEEP, null, true)), LOCK_EX);
    }

    /** "~45s", "~5m": for a menu line. */
    public static function short(int $seconds): string
    {
        return '~'.($seconds < 60 ? max(5, (int) (round($seconds / 5) * 5)).'s' : (int) round($seconds / 60).'m');
    }

    /** @return array<string, array{level: int, at: int}> */
    private function passedAll(): array
    {
        $file = dirname($this->path()).'/checks-passed.json';
        $json = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($json) ? $json : [];
    }

    /** "45 seconds", "about 2 minutes": rounded, since it is a guess. */
    public static function say(int $seconds): string
    {
        return match (true) {
            $seconds < 10 => 'a few seconds',
            $seconds < 90 => (int) (round($seconds / 5) * 5).' seconds',
            default => 'about '.(int) round($seconds / 60).' minutes',
        };
    }

    /** @return array<string, list<int>> */
    private function all(): array
    {
        $json = is_file($this->path()) ? json_decode((string) @file_get_contents($this->path()), true) : null;

        return is_array($json) ? $json : [];
    }

    private function key(string $project, string $command): string
    {
        return substr(sha1($project), 0, 12).' '.$command;
    }
}
