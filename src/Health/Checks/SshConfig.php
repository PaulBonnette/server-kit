<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** Reads the effective sshd settings (`sshd -T`). */
class SshConfig extends Check
{
    public function name(): string { return 'ssh'; }

    public function category(): string { return 'security'; }

    public function command(Server $server): ?string
    {
        return "asroot sshd -T 2>&1 | grep -iE '^(passwordauthentication|kbdinteractiveauthentication|permitrootlogin|pubkeyauthentication) |sudo:'";
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('needs root (passwordless sudo for sshd -T) to read SSH settings');
        }

        $known = ['passwordauthentication', 'kbdinteractiveauthentication', 'permitrootlogin', 'pubkeyauthentication'];
        $s = [];
        foreach ($output->lines() as $line) {
            [$k, $v] = array_pad(preg_split('/\s+/', strtolower(trim($line)), 2), 2, '');
            if (in_array($k, $known, true)) {
                $s[$k] = $v;
            }
        }
        if (! isset($s['passwordauthentication'], $s['permitrootlogin'])) {
            return Result::warn('could not read sshd settings', array_slice($output->lines(), 0, 3));
        }

        $problems = [];
        if (! $server->setting('security.ssh_password_login', false)) {
            if (($s['passwordauthentication'] ?? 'yes') !== 'no') {
                $problems[] = Result::fail('password login is on');
            }
            if (($s['kbdinteractiveauthentication'] ?? 'no') !== 'no') {
                $problems[] = Result::warn('keyboard-interactive login is on');
            }
        }
        if (! $server->setting('security.ssh_root_login', false)
            && ! in_array($s['permitrootlogin'] ?? 'yes', ['no', 'prohibit-password', 'without-password'], true)) {
            $problems[] = Result::fail("root can log in with a password (PermitRootLogin {$s['permitrootlogin']})");
        }

        return Result::worst($problems, 'key-only login, root '.(($s['permitrootlogin'] ?? '') === 'no' ? 'blocked' : 'key-only'));
    }
}
