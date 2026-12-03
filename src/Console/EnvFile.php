<?php

namespace PaulBonnette\ServerKit\Console;

/** Edits LSK_n_* lines in a .env file's text. */
final class EnvFile
{
    /**
     * Set LSK_n_USER for the server whose LSK_n_NAME is $server.
     * Returns the new text, or null if no LSK_n_NAME line names that server.
     */
    public static function setServerUser(string $content, string $server, string $user): ?string
    {
        if (! preg_match('/^LSK_(\d+)_NAME=["\']?'.preg_quote($server, '/').'["\']?\s*$/m', $content, $m)) {
            return null;
        }
        $n = $m[1];

        if (preg_match("/^LSK_{$n}_USER=.*$/m", $content)) {
            return preg_replace("/^LSK_{$n}_USER=.*$/m", "LSK_{$n}_USER={$user}", $content);
        }

        // No USER line yet: add one right after the NAME line.
        return preg_replace("/^(LSK_{$n}_NAME=.*)$/m", "$1\nLSK_{$n}_USER={$user}", $content, 1);
    }
}
