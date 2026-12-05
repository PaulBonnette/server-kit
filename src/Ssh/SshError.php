<?php

namespace PaulBonnette\ServerKit\Ssh;

use PaulBonnette\ServerKit\Servers\Server;

/** What an SSH failure means, in one line, with what to do when there's something to do. */
final class SshError
{
    public static function explain(Server $server, string $stderr): string
    {
        if (str_contains($stderr, 'REMOTE HOST IDENTIFICATION HAS CHANGED') || str_contains($stderr, 'Host key verification failed')) {
            return "the server's SSH host key changed! If you rebuilt it on purpose: composer server edit {$server->name} --forget-key";
        }
        if (preg_match('/Permission denied \(([^)]*)\)/', $stderr, $m)) {
            return ($server->user ?? "the login user")." doesn't accept your SSH key. A new server logs in as root: composer server edit {$server->name} --user=root";
        }

        return "can't connect: ".(self::firstLine($stderr) ?: 'ssh failed');
    }

    /** The first line that says something: not ssh's "Permanently added" note or a row of @ signs. */
    public static function firstLine(string $text): string
    {
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            if ($line !== '' && ! str_starts_with($line, 'Warning: Permanently added') && trim($line, '@') !== '') {
                return $line;
            }
        }

        return '';
    }
}
