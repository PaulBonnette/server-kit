<?php

namespace PaulBonnette\ServerKit\Console;

/** Edits SERVER_KIT_n_* lines in a .env file's text. */
final class EnvFile
{
    /**
     * Set SERVER_KIT_n_USER for the server whose SERVER_KIT_n_NAME is $server.
     * Returns the new text, or null if no NAME line names that server.
     */
    public static function setServerUser(string $content, string $server, string $user): ?string
    {
        $name = preg_quote($server, '/');
        if (! preg_match('/^(SERVER_KIT)_(\d+)_NAME=["\']?'.$name.'["\']?\s*$/m', $content, $m)) {
            return null;
        }
        $key = "{$m[1]}_{$m[2]}_USER";

        if (preg_match("/^{$key}=.*$/m", $content)) {
            return preg_replace("/^{$key}=.*$/m", "{$key}={$user}", $content);
        }

        // No USER line yet: add one right after the NAME line.
        return preg_replace("/^({$m[1]}_{$m[2]}_NAME=.*)$/m", "$1\n{$key}={$user}", $content, 1);
    }
}
