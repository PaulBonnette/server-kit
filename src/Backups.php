<?php

namespace PaulBonnette\ServerKit;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * Where a server's backups are: spatie/laravel-backup is the only way server-kit makes and checks them.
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

    /**
     * Where the backups are, or null when this server has none: spatie/laravel-backup writes them (composer server
     * backups sets it up) into storage/app/private, which also holds uploads, so only its zip files count.
     *
     * @return array{path: string, files: string}|null
     */
    public static function settings(Server $server): ?array
    {
        return $server->app === 'laravel' && $server->path !== null && self::spatie(self::folder($server))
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
