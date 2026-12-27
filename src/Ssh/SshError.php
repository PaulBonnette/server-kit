<?php

namespace PaulBonnette\ServerKit\Ssh;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Access;

/** What an SSH failure means: what is wrong in a few words, and what to look at or try. */
final class SshError
{
    /**
     * @param  string  $message  what is wrong: "No route to host"
     * @param  list<array{0: string, 1: string}>  $tries  what may be the case ("New address"), and the command or advice for it
     */
    private function __construct(public readonly string $message, public readonly ?int $port, public readonly array $tries) {}

    public static function read(Server $server, string $stderr): self
    {
        $edit = "composer server edit {$server->name}";
        $lockedOut = ['Locked out', Access::LOCKED_OUT];
        if (str_contains($stderr, 'REMOTE HOST IDENTIFICATION HAS CHANGED') || str_contains($stderr, 'Host key verification failed')) {
            return new self("the server's SSH host key changed", null, [
                ['Rebuilt it', "{$edit} --forget-key".($server->user === 'root' || $server->app !== 'laravel' ? '' : ' --user=root')],
                ['Not rebuilt', "don't connect: another machine may be answering"],
            ]);
        }
        if (preg_match('/Permission denied \(([^)]*)\)/', $stderr) === 1) {
            return new self(($server->user ?? 'the login user')." doesn't accept this computer's SSH key", null, [
                ['Key not installed', "composer server setup --server={$server->name}"],
                ...($server->user === 'root' || $server->user === null ? [] : [['New cloud server', "{$edit} --user=root  (it logs in as root at first)"]]),
                $lockedOut,
            ]);
        }

        $line = self::firstLine($stderr) ?: 'ssh failed';
        [$why, $port] = preg_match('/^ssh: connect to host \S+ port (\d+): (.+)$/', $line, $m) === 1
            ? [$m[2], (int) $m[1]] : [(string) preg_replace('/^ssh: /', '', $line), null];
        $moved = ['New address', "{$edit} --host=NEW-ADDRESS"];
        $tries = match (true) {
            preg_match('/Could not resolve|Name or service not known/i', $why) === 1 => [['Wrong name', 'check the address, and that you are online'], $moved],
            // Nothing answers at that address: far more often switched off or moved than locked out.
            preg_match('/No route to host|Host is down|timed out/i', $why) === 1 => [['Switched off', self::onYourNetwork($server) ? "check that it's on, and on your network" : "check that it's on"], $moved],
            preg_match('/refused/i', $why) === 1 => [['Just restarted', 'wait a minute, then try again']],
            default => [],
        };
        if (self::firewallMayBlock($server, $stderr) && ($where = self::whereYouAre(self::localIp(), self::publicIp())) !== null) {
            $tries[] = ['You moved', "{$where}, and SSH is open only to SERVER_KIT_SSH_FROM"];
        }

        return new self($why, $port, [...$tries, $lockedOut]);
    }

    /** "No route to host (port 22)" */
    public function said(): string
    {
        return $this->message.($this->port === null ? '' : " (port {$this->port})");
    }

    /** All of it on one line, for a command that has no room for a list. */
    public static function explain(Server $server, string $stderr): string
    {
        $error = self::read($server, $stderr);

        return "can't connect: {$error->said()}. ".implode('. ', array_map(fn ($try) => "{$try[0]}? {$try[1]}", $error->tries));
    }

    /** At home or in the office, rather than in the cloud. */
    private static function onYourNetwork(Server $server): bool
    {
        return str_ends_with($server->host, '.local')
            || (filter_var($server->host, FILTER_VALIDATE_IP) !== false && filter_var($server->host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false);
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
