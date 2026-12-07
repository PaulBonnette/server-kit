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

        $why = "can't connect: ".(self::firstLine($stderr) ?: 'ssh failed');

        return self::firewallMayBlock($server, $stderr) ? $why.'. '.self::newAddressHint($server) : $why;
    }

    /**
     * A timeout while SSH is open only to SERVER_KIT_SSH_FROM: most often you're
     * on an address the server's firewall hasn't been told about. A .env change
     * only reaches the server with setup, and setup needs SSH.
     */
    private static function firewallMayBlock(Server $server, string $stderr): bool
    {
        return preg_match('/timed out/i', $stderr) === 1
            && ! $server->setting('firewall.ssh_from_anywhere', false)
            && (array) $server->setting('firewall.sources.admin', []) !== [];
    }

    private static function newAddressHint(Server $server): string
    {
        return 'SSH is open only to the SERVER_KIT_SSH_FROM addresses of the last setup: on a new address, .env alone does not change the server. '
            ."From your provider's console: sudo ufw allow from <your IP> to any port {$server->port} proto tcp, "
            ."then composer server setup --server={$server->name} --no-upgrade";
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
