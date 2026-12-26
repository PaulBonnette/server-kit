<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * The login user has a backup key: with only one key, losing it (a dead
 * laptop, a wiped disk) means losing SSH to the server.
 */
class Access extends Check
{
    public function name(): string { return 'access'; }

    public function category(): string { return 'security'; }

    public function applies(Server $server): bool
    {
        return (int) $server->setting('security.min_keys', 2) > 0;
    }

    public function advice(Server $server): ?string
    {
        return "Make a backup key: ssh-keygen -t ed25519 -f ~/.ssh/backup_ed25519 -C backup  (skip this if you have one; afterwards keep the private file somewhere safe that is not this computer)\n"
            ."Add it to the server: composer server key --server={$server->name} --add=~/.ssh/backup_ed25519.pub\n"
            ."Test it: composer server access --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        f="$HOME/.ssh/authorized_keys"
        echo "user=$(id -un)"
        k=$(grep -vE '^[[:space:]]*(#|$)' "$f" 2>/dev/null | grep -cE '(^|[[:space:]])(ssh-(rsa|ed25519|dss)|ecdsa-sha2-|sk-)')
        echo "keys=${k:-0}"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $user = $p['user'] ?? '?';
        $keys = (int) ($p['keys'] ?? 0);
        $min = (int) $server->setting('security.min_keys', 2);
        $plural = $keys === 1 ? 'key' : 'keys';
        $hint = $this->advice($server);

        if ($keys === 0) {
            return Result::warn("{$user} has no keys in ~/.ssh/authorized_keys (logged in some other way)")->withHint($hint);
        }
        if ($keys < $min) {
            return Result::warn("{$user} has {$keys} {$plural}: lose ".($keys === 1 ? 'it' : 'them').' and you lose SSH')->withHint($hint);
        }

        return Result::ok("{$user} has {$keys} {$plural}");
    }
}
