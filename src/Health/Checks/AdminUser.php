<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * server-kit logs in as a non-root user that can use sudo without a password.
 *
 * That user is for server setup only. The app belongs to the app user
 * (app.user), which has no sudo, so server-kit must not log in as that one.
 * Logins are key-only, so the user has no password to type: sudo must not
 * ask for one.
 */
class AdminUser extends Check
{
    public function name(): string
    {
        return 'admin';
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
        return <<<'SH'
        echo "user=$(id -un)"
        echo "uid=$(id -u)"
        if [ "$(id -u)" = 0 ]; then echo "sudo=root"
        elif sudo -n true 2>/dev/null; then echo "sudo=nopasswd"
        elif id -Gn | tr ' ' '\n' | grep -qxE 'sudo|admin|wheel'; then echo "sudo=password"
        else echo "sudo=none"; fi
        k=$(grep -cE '^(ssh-|ecdsa-|sk-)' "$HOME/.ssh/authorized_keys" 2>/dev/null); echo "keys=${k:-0}"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $user = $p['user'] ?? '?';
        $want = (string) $server->setting('security.user', 'admin');
        $fix = "Run: composer server user --server={$server->name}";

        if ($server->app === 'laravel' && $user === (string) $server->setting('app.user', 'deploy')) {
            return Result::fail("logging in as {$user}, the app user: it runs the app, so it must not have sudo")
                ->withHint("{$fix}  (creates the admin user '{$want}')\nAfterwards: composer server setup --server={$server->name}  (takes sudo away from {$user})");
        }

        return match ($p['sudo'] ?? '') {
            'root' => Result::fail('logging in as root: use a non-root user with sudo (Composer and the app must not run as root)')
                ->withHint("{$fix}  (creates '{$want}' with sudo and your key, then turns off root and password login)"),
            'nopasswd' => Result::ok("{$user}, passwordless sudo, {$p['keys']} key".(($p['keys'] ?? '0') === '1' ? '' : 's')),
            'password', 'none' => Result::fail('no admin login yet')
                ->withHint("Run: composer server setup --server={$server->name}"),
            default => Result::warn('could not tell which user is logged in'),
        };
    }
}
