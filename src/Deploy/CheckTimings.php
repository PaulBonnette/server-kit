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
