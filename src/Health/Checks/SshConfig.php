<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * SSH accepts keys only: no password login of any kind, and root can't log in.
 * Reads the settings sshd actually uses (`sshd -T`), after every include.
 */
class SshConfig extends Check
{
    private const KEYS = [
        'passwordauthentication', 'kbdinteractiveauthentication', 'permitemptypasswords',
        'permitrootlogin', 'pubkeyauthentication',
    ];

    public function name(): string
    {
        return 'ssh';
    }

    public function category(): string
    {
        return 'security';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server user --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return "asroot sshd -T 2>&1 | grep -iE '^(".implode('|', self::KEYS).") |sudo:'";
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::fail('no admin login yet')
                ->withHint("Run: composer server setup --server={$server->name}");
        }

        $s = [];
        foreach ($output->lines() as $line) {
            [$k, $v] = array_pad(preg_split('/\s+/', strtolower(trim($line)), 2), 2, '');
            if (in_array($k, self::KEYS, true)) {
                $s[$k] = $v;
            }
        }
        if (! isset($s['passwordauthentication'], $s['permitrootlogin'])) {
            return Result::warn('could not read sshd settings', array_slice($output->lines(), 0, 3));
        }

        $fix = "Run: composer server user --server={$server->name}";
        $problems = [];

        if (! $server->setting('security.ssh_password_login', false)) {
            if ($s['passwordauthentication'] !== 'no') {
                $problems[] = Result::fail('password login is allowed (PasswordAuthentication yes)')->withHint($fix);
            }
            if (($s['kbdinteractiveauthentication'] ?? 'no') !== 'no') {
                $problems[] = Result::fail('password login through PAM is allowed (KbdInteractiveAuthentication yes)')->withHint($fix);
            }
            if (($s['permitemptypasswords'] ?? 'no') !== 'no') {
                $problems[] = Result::fail('accounts with no password can log in (PermitEmptyPasswords yes)')->withHint($fix);
            }
        }

        if (($s['pubkeyauthentication'] ?? 'yes') !== 'yes') {
            $problems[] = Result::fail('key login is turned off (PubkeyAuthentication no)');
        }

        if (! $server->setting('security.ssh_root_login', false)) {
            $problems[] = match ($s['permitrootlogin']) {
                'no' => Result::ok(),
                'prohibit-password', 'without-password' => Result::warn('root can log in with a key (PermitRootLogin prohibit-password)')->withHint($fix),
                'forced-commands-only' => Result::warn('root can log in for forced commands (PermitRootLogin forced-commands-only)'),
                default => Result::fail("root can log in with a password (PermitRootLogin {$s['permitrootlogin']})")->withHint($fix),
            };
        }

        return Result::worst($problems, 'keys only, no root login');
    }
}
