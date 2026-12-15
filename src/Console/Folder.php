<?php

namespace PaulBonnette\ServerKit\Console;

/** A folder, as messages say it. */
final class Folder
{
    /** As it can be typed: ~ for home, quoted when it needs it. */
    public static function path(string $folder): string
    {
        $home = rtrim((string) getenv('HOME'), '/');
        if ($home !== '' && str_starts_with($folder, "{$home}/") && preg_match('#^[\w./-]+$#', $short = substr($folder, strlen($home) + 1))) {
            return "~/{$short}";
        }

        return preg_match('#^[\w./~-]+$#', $folder) ? $folder : escapeshellarg($folder);
    }
}
