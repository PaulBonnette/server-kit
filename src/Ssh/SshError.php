<?php

namespace PaulBonnette\ServerKit\Ssh;

use PaulBonnette\ServerKit\Servers\Server;

/** What an SSH failure means, in one line, with what to do when there's something to do. */
final class SshError
{
    public static function explain(Server $server, string $stderr): string
    {
        if (str_contains($stderr, 'REMOTE HOST IDENTIFICATION HAS CHANGED') || str_contains($stderr, 'Host key verification failed')) {
            return "{$server->host}'s SSH host key changed since you last connected, so SSH refuses (it could be someone in between). "
                ."Rebuilt the server? Then: composer server edit {$server->name} --forget-key. If not, find out why first.";
        }
        if (preg_match('/Permission denied \(([^)]*)\)/', $stderr, $m)) {
            return "{$server->destination()} doesn't accept your SSH key ({$m[1]}). Right user? A new server logs in as root: composer server edit {$server->name} --user=root";
        }

        return self::firstLine($stderr) ?: 'ssh failed';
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
