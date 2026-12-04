<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Servers\ServerList;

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

    /**
     * Add $address to the SSH sources: the server's own SERVER_KIT_n_SSH_FROM
     * line if it has one, otherwise SERVER_KIT_SSH_FROM (added at the end if missing).
     *
     * @return array{0: string, 1: string} the new text and the key that changed
     */
    public static function addSshFrom(string $content, string $server, string $address): array
    {
        $key = 'SERVER_KIT_SSH_FROM';
        $name = preg_quote($server, '/');
        if (preg_match('/^SERVER_KIT_(\d+)_NAME=["\']?'.$name.'["\']?\s*$/m', $content, $m)
            && preg_match("/^SERVER_KIT_{$m[1]}_SSH_FROM=/m", $content)) {
            $key = "SERVER_KIT_{$m[1]}_SSH_FROM";
        }

        if (preg_match("/^{$key}=(.*)$/m", $content, $line)) {
            $list = ServerList::addresses($line[1]);
            if (! in_array($address, $list, true)) {
                $list[] = $address;
            }

            return [preg_replace("/^{$key}=.*$/m", $key.'='.implode(',', $list), $content, 1), $key];
        }

        $content = rtrim($content, "\n");

        return [($content === '' ? '' : $content."\n\n")."# Who may SSH into the servers (server-kit firewall): IPs or CIDR ranges, comma separated.\n{$key}={$address}\n", $key];
    }
}
