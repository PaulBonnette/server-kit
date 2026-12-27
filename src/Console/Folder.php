<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Servers\Server;

/** A folder, as messages say it. */
final class Folder
{
    /** The commands that work with the project's own code, so run in its folder (they use InItsProject). */
    public const IN_ITS_PROJECT = ['setup', 'deploy', 'sitemap', 'backups'];

    /** The server's own project, when that is another Laravel project than this one (SERVER_KIT_PROJECTS). */
    public static function ofOtherProject(Server $server): ?string
    {
        $folder = (string) $server->setting('home', '');

        // No 'home': the server is this project's own. Not Laravel: nothing can be run there.
        return $folder === '' || config('server-kit.stay_here') || ! is_file("{$folder}/artisan") || realpath($folder) === realpath(base_path())
            ? null : (string) realpath($folder);   // listed as ../shop: said, and typed, in full
    }

    public static function hasServerKit(string $folder): bool
    {
        return is_file("{$folder}/vendor/paulbonnette/server-kit/composer.json");
    }

    /** A check's advice with "cd ~/shop && " before a command that would refuse to run here. */
    public static function inAdvice(string $advice, Server $server): string
    {
        $folder = self::ofOtherProject($server);
        if ($folder === null || ! self::hasServerKit($folder)) {
            return $advice;
        }
        // The first command of a line is the one to copy; after "&& " it is part of a longer one that has its folder.
        $first = '/^((?:(?!composer server ).)*)(?<!&& )(composer server (?:'.implode('|', self::IN_ITS_PROJECT).')(?![\w-]))/mu';

        return (string) preg_replace_callback($first, fn ($m) => $m[1].'cd '.self::path($folder).' && '.$m[2], $advice);
    }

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
