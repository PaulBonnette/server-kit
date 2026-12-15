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
            return "the server's SSH host key changed! If you rebuilt it on purpose: composer server edit {$server->name} --forget-key".($server->user === 'root' || $server->app !== 'laravel' ? '' : ' --user=root');
        }
        if (preg_match('/Permission denied \(([^)]*)\)/', $stderr, $m)) {
            return ($server->user ?? 'the login user')." doesn't accept your SSH key: this computer's key is not on the server. To install it: composer server setup --server={$server->name}"
                .($server->user === 'root' || $server->user === null ? '' : " (a new cloud server logs in as root: composer server edit {$server->name} --user=root)")
                .'. Locked out? '.\PaulBonnette\ServerKit\Setup\Access::LOCKED_OUT;
        }

        $why = "can't connect: ".(self::firstLine($stderr) ?: 'ssh failed');
        $where = self::firewallMayBlock($server, $stderr) ? self::whereYouAre(self::localIp(), self::publicIp()) : null;

        // Nothing answers at that address: far more often switched off or moved than locked out.
        $gone = preg_match('/No route to host|Could not resolve|Name or service not known|Host is down/i', $stderr) === 1
            ? ". Is it switched on and on the network? If its address changed: composer server edit {$server->name} --host=NEW-ADDRESS" : '';

        return ($where ? "{$why} ({$where})" : $why).$gone.'. Locked out? '.\PaulBonnette\ServerKit\Setup\Access::LOCKED_OUT;
    }

    /**
     * Both addresses, since either can be the one the firewall sees: the local
     * one for a server on your network (a Pi), the public one for a cloud server.
     */
    public static function whereYouAre(?string $local, ?string $public): ?string
    {
        $parts = array_filter(['local' => $local, 'public' => $public]);

        return $parts === [] ? null
            : "you're at ".implode(', ', array_map(fn ($ip, $kind) => "{$ip} {$kind}", $parts, array_keys($parts)));
    }

    /** The address this computer sends from on its network: a UDP "connect" sends nothing. */
    private static function localIp(): ?string
    {
        $socket = @stream_socket_client('udp://8.8.8.8:53', $errno, $error, 1);
        if ($socket === false) {
            return null;
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $ip = substr($name, 0, (int) strrpos($name, ':'));

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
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
