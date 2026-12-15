<?php

namespace PaulBonnette\ServerKit\Console;

/** A command in another project's folder, on this terminal, so its questions are asked and answered here. */
class ProjectRun
{
    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    public function run(array $command, string $folder, array $env): int
    {
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $folder, $env);

        return is_resource($process) ? proc_close($process) : 1;
    }

    /** A folder as it can be typed: ~ for home, quoted when it needs it. */
    public static function path(string $folder): string
    {
        $home = rtrim((string) getenv('HOME'), '/');
        if ($home !== '' && str_starts_with($folder, "{$home}/") && preg_match('#^[\w./-]+$#', $short = substr($folder, strlen($home) + 1))) {
            return "~/{$short}";
        }

        return preg_match('#^[\w./~-]+$#', $folder) ? $folder : escapeshellarg($folder);
    }
}
