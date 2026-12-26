<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * The app user (app.user) exists, owns the app folder, and can't become root:
 * no sudo rule and not in a sudo group. Everything the app and its dependencies
 * run (Composer scripts, Artisan, the scheduler) runs as this user, so sudo
 * here would hand root to any bad package. A warning if it can log in over SSH.
 */
class AppUser extends Check
{
    public function name(): string
    {
        return 'app-user';
    }

    public function category(): string
    {
        return 'security';
    }

    public function applies(Server $server): bool
    {
        return $server->app === 'laravel';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        $user = self::arg((string) $server->setting('app.user', 'deploy'));
        $path = self::arg((string) $server->path);

        return <<<SH
        u={$user}
        id "\$u" >/dev/null 2>&1 || { echo "exists=no"; exit 0; }
        echo "exists=yes"
        echo "groups=\$(id -nG "\$u" | tr ' ' '\\n' | grep -xE 'sudo|admin|wheel' | tr '\\n' ' ')"
        rules=\$(asroot sudo -l -U "\$u" 2>&1)
        case "\$rules" in
          *"sudo:"*) printf '%s\\n' "\$rules" | head -1 ;;
          *"not allowed to run sudo"*) echo "sudo=no" ;;
          *) echo "sudo=yes" ;;
        esac
        home=\$(getent passwd "\$u" | cut -d: -f6)
        k=\$(asroot grep -cE '^(ssh-|ecdsa-|sk-)' "\$home/.ssh/authorized_keys" 2>/dev/null); echo "keys=\${k:-0}"
        p={$path}
        if [ -n "\$p" ] && [ -d "\$p" ]; then echo "owner=\$(stat -c %U "\$p")"; fi
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $user = (string) $server->setting('app.user', 'deploy');
        $setup = "Run: composer server setup --server={$server->name}";

        if (($p['exists'] ?? '') === 'no') {
            return Result::fail("app user {$user} doesn't exist")->withHint($setup);
        }
        if ($output->needsSudo()) {
            return Result::skip("can't check {$user}'s sudo rights without sudo");
        }

        $groups = trim($p['groups'] ?? '');
        $results = [];
        if (($p['sudo'] ?? '') === 'yes' || $groups !== '') {
            $results[] = Result::fail("{$user} runs the app but can use sudo".($groups !== '' ? " (group {$groups})" : '').': a bad dependency could become root')
                ->withHint("{$setup}  (takes server-kit's sudo away; remove any other sudoers rule for {$user} yourself)");
        }
        if (isset($p['owner']) && $p['owner'] !== $user) {
            $results[] = Result::fail("{$server->path} belongs to {$p['owner']}, not {$user}")->withHint($setup);
        }
        $keys = (int) ($p['keys'] ?? 0);
        if ($keys > 0) {
            $results[] = Result::warn("{$user} can log in over SSH ({$keys} key".($keys === 1 ? '' : 's').'): it never needs to')
                ->withHint("Remove them: composer server run --server={$server->name} -- sudo truncate -s0 ~{$user}/.ssh/authorized_keys");
        }

        return Result::worst($results, "{$user}: no sudo, no SSH login".(isset($p['owner']) ? ", owns {$server->path}" : ''));
    }
}
