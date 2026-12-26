<?php

namespace PaulBonnette\ServerKit;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * The project server-kit deploys and compares servers with: its git repository,
 * front end and app folder name. Normally the Laravel project it runs in; the
 * selftest points it at the test app it cloned (config server-kit.project).
 */
final class Project
{
    /**
     * Work on $server: a server listed from a sibling Laravel project (SERVER_KIT_PROJECTS) has its code
     * there, every other one here.
     */
    public static function use(Server $server): void
    {
        if (config('server-kit.project_here') === null) {
            config(['server-kit.project_here' => self::path()]);
        }
        $home = (string) $server->setting('home', '');
        config(['server-kit.project' => $home !== '' && is_file("{$home}/artisan") ? $home : config('server-kit.project_here')]);
    }

    public static function path(): string
    {
        return (string) (config('server-kit.project') ?: base_path());
    }
}
