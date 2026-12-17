<?php

namespace PaulBonnette\ServerKit;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * Where a server's backups are. The project says ('backups' in config/server-kit.php); a Laravel project with
 * spatie/laravel-backup needs to say nothing, as that package's own folder is known.
 */
final class Backups
{
    public const PACKAGE = 'spatie/laravel-backup';

    /** The server's project on this computer. */
    public static function folder(Server $server): string
    {
        $home = (string) $server->setting('home', '');

        return $home !== '' && is_file("{$home}/artisan") ? $home : Project::path();
    }

    public static function spatie(string $folder): bool
    {
        $composer = json_decode((string) @file_get_contents("{$folder}/composer.json"), true);

        return isset($composer['require'][self::PACKAGE]);
    }

    /** @return array{path: string, files?: string, max_age?: string}|null null when backups are off */
    public static function settings(Server $server): ?array
    {
        $set = $server->setting('backups');
        if (is_array($set)) {
            return (string) ($set['path'] ?? '') === '' ? null : $set;
        }

        // storage/app/private also holds uploads: only the package's zip files count.
        return str_starts_with($server->type, 'laravel') && self::spatie(self::folder($server))
            ? ['path' => 'storage/app/private', 'files' => '*.zip']
            : null;
    }

    /**
     * Shell that sets $p to the folder the backups are in. A path without a leading / is inside the app's
     * folder (its current release when there is one), so one setting serves every app.
     */
    public static function pathScript(Server $server): string
    {
        $path = (string) (self::settings($server)['path'] ?? '');
        if (str_starts_with($path, '/') || $server->path === null) {
            return 'p='.escapeshellarg($path);
        }

        return 'd='.escapeshellarg($server->path).'; [ -d "$d/current" ] && d="$d/current"; p="$d"/'.escapeshellarg($path);
    }
}
