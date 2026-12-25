<?php

namespace PaulBonnette\ServerKit\Deploy;

use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Copy a folder on this computer to the server with rsync (a source that is a folder, not git).
 * The server's own files stay: what the project's .gitignore lists, and the .env, the virtualenv,
 * vendor and storage on the server are neither sent nor deleted.
 */
final class Upload
{
    /** Never sent, never deleted on the server. */
    public static function excludes(Server $server): array
    {
        $common = [...DeployScripts::EDITOR_COPIES, '.git/', '.DS_Store', '__pycache__/', '*.pyc', 'node_modules/', '/.env'];
        if ($server->app === 'python') {
            return [...$common, '/'.trim((string) ($server->setting('python.venv') ?: '.venv'), '/').'/'];
        }

        // Laravel: what composer, the app and the front-end build make on the server.
        return [...$common, '/vendor/', '/storage/', '/bootstrap/cache/', '/public/build/', '/public/hot', '/public/storage'];
    }

    /**
     * The rsync command: as the app user on the server (so the files are theirs), everything in
     * the folder except what .gitignore and excludes() name, and files removed here are removed there.
     *
     * @return list<string>
     */
    public static function command(Ssh $ssh, Server $server, string $folder, string $path, ?string $appUser): array
    {
        $login = $ssh->command($server);
        array_pop($login);   // the destination: rsync adds it
        $command = [
            'rsync', '-rltpz', '--no-owner', '--no-group', '--chmod=go+rX', '--delete', '--stats',
            '-e', implode(' ', array_map('escapeshellarg', $login)),
            '--rsync-path='.($appUser === null ? 'rsync' : 'sudo -n -u '.escapeshellarg($appUser).' -H rsync'),
            '--filter=:- .gitignore',
        ];
        foreach (self::excludes($server) as $pattern) {
            $command[] = '--exclude='.$pattern;
        }
        $command[] = rtrim($folder, '/').'/';
        $command[] = $server->destination().':'.rtrim($path, '/').'/';

        return $command;
    }

    /** "Number of regular files transferred: 12" from rsync --stats. */
    public static function transferred(string $stats): int
    {
        return preg_match('/Number of (?:regular )?files transferred: ([\d,]+)/', $stats, $m) ? (int) str_replace(',', '', $m[1]) : 0;
    }
}
