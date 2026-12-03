<?php

namespace PaulBonnette\ServerKit\Console;

/** Read one line from a stream, giving up after a number of seconds. */
final class TimedAnswer
{
    /**
     * @param  resource  $stream
     * @return string|null the line without its newline, or null when time ran out (or the stream closed)
     */
    public static function read($stream, int $seconds): ?string
    {
        $deadline = microtime(true) + $seconds;

        while (($left = $deadline - microtime(true)) > 0) {
            $read = [$stream];
            $write = $except = null;
            $ready = @stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1e6));
            if ($ready === false) {
                return null;
            }
            if ($ready > 0) {
                $line = fgets($stream);

                return $line === false ? null : rtrim($line, "\r\n");
            }
        }

        return null;
    }

    /** y/yes = true, anything else (including no answer) = false. */
    public static function isYes(?string $answer): bool
    {
        return in_array(strtolower(trim((string) $answer)), ['y', 'yes'], true);
    }
}
