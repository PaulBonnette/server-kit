<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Who else can log in: a second root, an account without a password, or a login that isn't the one server-kit uses.
 * A cloud server often comes with one (ubuntu, debian) that has your first key and may use sudo: a key you take away from
 * the admin user would still work there. The admin user and the app user have checks of their own (admin, app-user), and
 * root's login is in ssh.
 */
class Accounts extends Check
{
    public function name(): string
    {
        return 'accounts';
    }

    public function category(): string
    {
        return 'security';
    }

    public function advice(Server $server): ?string
    {
        return "See: composer server run --server={$server->name} -- cat /etc/passwd";
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        echo "me=$(id -un)"
        asroot sh -c '
          echo "read=yes"
          awk -F: "\$3 == 0 && \$1 != \"root\" {print \"root=\" \$1}" /etc/passwd
          awk -F: "\$2 == \"\" {print \"empty=\" \$1}" /etc/shadow
          today=$(( $(date +%s) / 86400 ))
          awk -F: "\$7 !~ /(nologin|false|sync)\$/ && \$3 != 0 {print \$1 \":\" \$3 \":\" \$6}" /etc/passwd | while IFS=: read -r u uid home; do
            expire=$(awk -F: -v u="$u" "\$1 == u {print \$8}" /etc/shadow)
            if [ -n "$expire" ] && [ "$expire" -le "$today" ]; then continue; fi
            keys=$(cat "$home/.ssh/authorized_keys" "$home/.ssh/authorized_keys2" 2>/dev/null | grep -cE "(^|[[:space:]])(ssh-(rsa|ed25519|dss)|ecdsa-sha2-|sk-)")
            pw=$(awk -F: -v u="$u" "\$1 == u && \$2 ~ /^[\$]/ {print \"yes\"}" /etc/shadow)
            [ "$keys" -gt 0 ] || [ -n "$pw" ] || continue
            sudo=no
            if id -nG "$u" | tr " " "\n" | grep -qxE "sudo|admin|wheel|docker|lxd"; then sudo=yes; else
              case "$(sudo -l -U "$u" 2>/dev/null)" in *"may run the following"*) sudo=yes;; esac; fi
            echo "login=$u $keys ${pw:-no} $sudo $uid"
          done'
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }
        $p = $output->pairs();
        if (! isset($p['read'], $p['me'])) {
            return Result::warn('could not read the accounts', array_slice($output->lines(), 0, 3));
        }
        $listed = fn (string $key) => array_map(fn ($l) => substr($l, strlen($key) + 1), array_values(array_filter($output->lines(), fn ($l) => str_starts_with($l, "{$key}="))));
        $run = "composer server run --server={$server->name} -- sudo";
        $results = [];

        foreach ($listed('root') as $user) {
            $results[] = Result::fail("{$user} is a second root (user number 0)")
                ->withHint("See when it came: {$run} journalctl -g {$user} -n 20  (not yours? Someone broke in)");
        }
        foreach ($listed('empty') as $user) {
            $results[] = Result::fail("{$user} has an empty password")->withHint("Run: {$run} passwd -l {$user}");
        }

        $known = [$p['me'], ...array_map(strval(...), (array) $server->setting('security.logins', []))];
        if ($server->app === 'laravel') {
            $known[] = (string) $server->setting('app.user', 'deploy');   // app-user says so when it can log in
        }
        $can = [$p['me']];
        foreach ($listed('login') as $login) {
            [$user, $keys, $password, $sudo, $uid] = explode(' ', $login) + [1 => '0', 'no', 'no', '1000'];
            if (in_array($user, $known, true)) {
                $can[] = $user;

                continue;
            }
            $results[] = Result::warn("{$user} can also log in"
                .((int) $keys > 0 ? '' : ' with a password').($sudo === 'yes' ? ' and become root' : ''))
                ->withHint(((int) $uid >= 1000 ? "Run: composer server user --server={$server->name} --disable={$user}"
                    : "Run: {$run} usermod --expiredate 1 --shell /usr/sbin/nologin {$user}")   // a program's account: `user` leaves those alone
                    .'  (needed? Add it to security.logins instead)');
        }

        return Result::worst($results, 'only '.implode(', ', array_unique($can)).' can log in');
    }
}
