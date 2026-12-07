<?php

namespace PaulBonnette\ServerKit\Ssh;

use Illuminate\Support\Facades\Http;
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
        $ip = self::firewallMayBlock($server, $stderr) ? self::publicIp() : null;

        return $ip ? "{$why} (you're at {$ip})" : $why;
    }

    /**
     * A timeout while SSH is open only to SERVER_KIT_SSH_FROM: most often you're
     * on an address the server's firewall hasn't been told about yet.
     */
    private static function firewallMayBlock(Server $server, string $stderr): bool
    {
        return preg_match('/timed out/i', $stderr) === 1
            && ! $server->setting('firewall.ssh_from_anywhere', false)
            && (array) $server->setting('firewall.sources.admin', []) !== [];
    }

    private static ?string $publicIp = null;

    /** This computer's public address, looked up once, or null when the lookup fails. */
    private static function publicIp(): ?string
    {
        if (self::$publicIp === null) {
            try {
                self::$publicIp = trim(Http::timeout(5)->get('https://api.ipify.org')->body());
            } catch (\Throwable) {
                self::$publicIp = '';
            }
            if (filter_var(self::$publicIp, FILTER_VALIDATE_IP) === false) {
                self::$publicIp = '';
            }
        }

        return self::$publicIp ?: null;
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
