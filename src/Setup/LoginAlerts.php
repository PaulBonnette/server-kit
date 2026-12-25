<?php

namespace PaulBonnette\ServerKit\Setup;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * A message on your phone (ntfy) when certain users log in over SSH: every
 * login, or only the first one from a new address (security.login_alerts).
 *
 * PAM runs a small script on the server for each SSH session (pam_exec,
 * 'optional', so it can never block a login). The ntfy topic is in .env
 * (SERVER_KIT_NTFY_TOPIC) and on the server in a file only root can read.
 *
 * Failed logins (security.failed_login_alerts) go through fail2ban: a jail
 * with its standard sshd filter that counts one failure, and whose only
 * action sends the message. It blocks nothing (the sshd jail does that) and
 * then leaves the address alone for an hour, so a burst is one message.
 */
final class LoginAlerts
{
    public const SCRIPT = '/usr/local/lib/server-kit/login-alert';

    public const CONF = '/etc/server-kit/login-alert.conf';

    public const SEEN = '/var/lib/server-kit/login-alert';

    public const PAM = '/etc/pam.d/sshd';

    public const FAILED_SCRIPT = '/usr/local/lib/server-kit/failed-login-alert';

    public const JAIL = 'server-kit-failed-login';

    public const JAIL_FILE = '/etc/fail2ban/jail.d/server-kit-alerts.local';

    public const ACTION_FILE = '/etc/fail2ban/action.d/server-kit-ntfy.conf';

    public const MODES = ['always', 'first-time'];

    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }

    SH;

    /**
     * The users to watch, and when: ['root' => 'always', 'admin' => 'first-time'].
     *
     * @return array<string, string>
     */
    public static function users(Server $server): array
    {
        $users = [];
        foreach ((array) $server->setting('security.login_alerts', []) as $user => $mode) {
            $user = (string) $user;
            if ($mode === false || $mode === null) {
                continue;   // a default turned off in the project's config (keyed settings merge key by key)
            }
            if (! preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $user)) {
                throw new InvalidArgumentException("security.login_alerts: '{$user}' is not a user name.");
            }
            if (! in_array($mode, self::MODES, true)) {
                throw new InvalidArgumentException("security.login_alerts.{$user}: use 'always' or 'first-time', not ".json_encode($mode).'.');
            }
            $users[$user] = $mode;
        }

        return $users;
    }

    /** A message for every failed SSH login (security.failed_login_alerts), through fail2ban. */
    public static function failedLogins(Server $server): bool
    {
        return (bool) $server->setting('security.failed_login_alerts', true) && (bool) $server->setting('security.fail2ban', true);
    }

    /** Anything to install: login alerts for some user, or failed-login alerts. */
    public static function wanted(Server $server): bool
    {
        return self::users($server) !== [] || self::failedLogins($server);
    }

    /** What is watched, in words: "root logs in, admin logs in from a new address, a login fails". */
    public static function describe(Server $server): string
    {
        $users = self::users($server);
        $parts = array_map(fn ($u, $m) => "{$u} logs in".($m === 'always' ? '' : ' from a new address'), array_keys($users), $users);
        if (self::failedLogins($server)) {
            $parts[] = 'an SSH login fails';
        }

        return implode(', ', $parts);
    }

    /** fail2ban's jail and action for failed logins. */
    public static function jail(): string
    {
        $jail = self::JAIL;

        return <<<CONF
        # Written by server-kit (composer server alerts): changes here are replaced.
        # A message on your phone for a failed SSH login. One failure is enough; nothing is
        # blocked (the sshd jail does that); the address is then left alone for an hour.
        [{$jail}]
        enabled = true
        backend = systemd
        filter = sshd
        journalmatch = _SYSTEMD_UNIT=ssh.service + _SYSTEMD_UNIT=sshd.service + _COMM=sshd + _COMM=sshd-session + _COMM=sshd-auth
        maxretry = 1
        findtime = 10m
        bantime = 1h
        action = server-kit-ntfy
        CONF;
    }

    public static function action(): string
    {
        $script = self::FAILED_SCRIPT;

        return <<<CONF
        # Written by server-kit (composer server alerts): changes here are replaced.
        # Sends a message (ntfy); blocks nothing. Not again for addresses fail2ban restores at a restart.
        [Definition]
        norestored = 1
        actionstart =
        actionstop =
        actioncheck =
        actionban = {$script} <ip> <failures>
        actionunban =
        CONF;
    }

    /**
     * The topic, for output people may paste somewhere: its start only, e.g.
     * "server-kit-0a1b… (SERVER_KIT_NTFY_TOPIC in .env)". Anyone with the whole topic reads the alerts.
     */
    public static function masked(string $topic): string
    {
        return substr($topic, 0, min(15, intdiv(strlen($topic), 2))).'… (SERVER_KIT_NTFY_TOPIC in .env)';
    }

    /** The ntfy topic (SERVER_KIT_NTFY_TOPIC), or null when there is none yet. */
    public static function topic(Server $server): ?string
    {
        $topic = trim((string) $server->setting('notify.topic', ''));
        if ($topic === '') {
            return null;
        }
        if (! self::validTopic($topic)) {
            throw new InvalidArgumentException('SERVER_KIT_NTFY_TOPIC: use letters, digits, - and _ (64 at most).');
        }

        return $topic;
    }

    public static function validTopic(string $topic): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $topic) === 1;
    }

    /** The ntfy server (SERVER_KIT_NTFY_URL), without a trailing slash. */
    public static function url(Server $server): string
    {
        $url = rtrim(trim((string) ($server->setting('notify.url') ?: 'https://ntfy.sh')), '/');
        if (! preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $url)) {
            throw new InvalidArgumentException("SERVER_KIT_NTFY_URL: '{$url}' is not a plain http(s) address.");
        }

        return $url;
    }

    /** For 'always': logins from the same address within this many seconds of the last are one message. */
    public static function quietSeconds(Server $server): int
    {
        return max(0, (int) round(60 * (float) $server->setting('notify.quiet_minutes', 10)));
    }

    /** A topic nobody will guess: anyone who knows it can read the messages. */
    public static function newTopic(): string
    {
        return 'server-kit-'.bin2hex(random_bytes(12));
    }

    /** What the server keeps in CONF (read by the script with `.`). */
    public static function conf(Server $server, string $topic): string
    {
        $users = self::users($server);
        $list = fn (string $mode) => implode(' ', array_keys(array_filter($users, fn ($m) => $m === $mode)));

        return implode("\n", [
            '# Written by server-kit (composer server alerts): changes here are replaced.',
            'NAME='.escapeshellarg($server->name),
            'NTFY_URL='.escapeshellarg(self::url($server)),
            'NTFY_TOPIC='.escapeshellarg($topic),
            'ALWAYS='.escapeshellarg($list('always')),
            'FIRST_TIME='.escapeshellarg($list('first-time')),
            'QUIET='.self::quietSeconds($server),
        ]);
    }

    /**
     * Install or update: the script, its settings, the PAM line, then a test
     * message sent from the server. The address this connection comes from
     * counts as known for the connecting user, so first-time doesn't message
     * you about yourself. Safe to run again.
     */
    public static function install(Server $server, string $topic, bool $alwaysTest = true): string
    {
        $always = $alwaysTest ? 'yes' : 'no';
        $script = escapeshellarg(rtrim((string) file_get_contents(dirname(__DIR__, 2).'/resources/login-alert.sh')));
        $conf = escapeshellarg(self::conf($server, $topic));
        $url = escapeshellarg(self::url($server).'/'.$topic);
        $name = escapeshellarg($server->name);
        [$scriptPath, $confPath, $seen, $pam] = [self::SCRIPT, self::CONF, self::SEEN, self::PAM];
        $users = self::users($server);
        $who = implode(', ', array_map(fn ($u, $m) => "{$u} ({$m})", array_keys($users), $users));
        $first = escapeshellarg(' '.implode(' ', array_keys(array_filter($users, fn ($m) => $m === 'first-time'))).' ');
        $hasUsers = $users === [] ? 'no' : 'yes';
        $failed = self::failedLogins($server) ? 'yes' : 'no';
        $failedScript = escapeshellarg(rtrim((string) file_get_contents(dirname(__DIR__, 2).'/resources/failed-login-alert.sh')));
        $action = escapeshellarg(self::action());
        $jail = escapeshellarg(self::jail());
        [$failedPath, $actionFile, $jailFile, $jailName] = [self::FAILED_SCRIPT, self::ACTION_FILE, self::JAIL_FILE, self::JAIL];
        $pamOff = self::pamOff();
        $failedOff = self::failedOff();

        return self::PRELUDE.<<<SH
        if ! asroot sshd -T 2>/dev/null | grep -qi '^usepam yes'; then
          echo "error=sshd has UsePAM off, so it would never run the login alert"; exit 1
        fi
        if ! command -v curl >/dev/null; then
          asroot env DEBIAN_FRONTEND=noninteractive apt-get -y -q -o DPkg::Lock::Timeout=300 install --no-install-recommends curl >/dev/null
        fi
        changed=no
        put() { if [ "\$(asroot cat "\$1" 2>/dev/null)" != "\$3" ]; then asroot install -d -m 755 "\$(dirname "\$1")"; printf '%s\\n' "\$3" | asroot tee "\$1" >/dev/null; changed=yes; fi; asroot chown root:root "\$1"; asroot chmod "\$2" "\$1"; }
        put {$confPath} 600 {$conf}
        if [ {$hasUsers} = yes ]; then
          put {$scriptPath} 755 {$script}
          if ! grep -qF {$scriptPath} {$pam}; then
            printf '\\n# server-kit: a message on your phone when certain users log in (composer server alerts)\\nsession optional pam_exec.so quiet %s\\n' {$scriptPath} | asroot tee -a {$pam} >/dev/null
            changed=yes
          fi
          echo "step=login alerts on for {$who}"
        else
          {$pamOff}
        fi

        # Failed logins: fail2ban's jail and action.
        if [ {$failed} = yes ]; then
          if ! command -v fail2ban-client >/dev/null; then
            echo "step=fail2ban isn't installed, so failed logins send no message (setup installs it)"
          else
            before=\$changed; changed=no
            put {$failedPath} 755 {$failedScript}
            put {$actionFile} 644 {$action}
            put {$jailFile} 644 {$jail}
            if [ \$changed = yes ] || ! asroot fail2ban-client status {$jailName} >/dev/null 2>&1; then
              changed=yes
              asroot fail2ban-client reload >/dev/null 2>&1 || asroot systemctl restart fail2ban
            fi
            [ \$before = yes ] && changed=yes
            for i in 1 2 3 4 5 6 7 8 9 10; do asroot fail2ban-client status {$jailName} >/dev/null 2>&1 && break; sleep 1; done
            if ! asroot fail2ban-client status {$jailName} >/dev/null 2>&1; then
              echo "error=fail2ban didn't start the {$jailName} jail: \$(asroot journalctl -u fail2ban -n 3 --no-pager -o cat 2>/dev/null | tr '\\n' ' ')"; exit 1
            fi
            echo "step=a failed SSH login sends a message (fail2ban jail {$jailName}; one per address an hour)"
          fi
        else
          {$failedOff}
        fi

        # This connection's address is known for the user it logs in as.
        me=\$(id -un); from=\${SSH_CONNECTION%% *}; first={$first}
        if [ -n "\$from" ] && case "\$first" in *" \$me "*) true;; *) false;; esac; then
          place=\$from
          case "\$from" in *:*) place=\$(python3 -c 'import ipaddress, sys; print(ipaddress.ip_network(sys.argv[1] + "/64", strict=False))' "\$from" 2>/dev/null) || place=\$from ;; esac
          asroot install -d -m 700 {$seen}
          if ! asroot grep -qxF "\$place" "{$seen}/\$me" 2>/dev/null; then
            echo "\$place" | asroot tee -a "{$seen}/\$me" >/dev/null
          fi
          echo "step=\$from counts as known for \$me (no message for this computer)"
        fi

        # A test message when something changed (or always, when asked): a setup run again stays quiet.
        if [ \$changed = no ] && [ {$always} = no ]; then
          echo "step=login alerts already in place, nothing changed (to send a test message: composer server alerts --test)"
          exit 0
        fi
        if ! out=\$(curl -fsS -m 10 -H "Title: server-kit on "{$name} -H "Tags: key" -d "Login alerts are on for "{$name}". This is a test." {$url} 2>&1); then
          echo "error=installed, but the server couldn't send a test message: \$out"; exit 1
        fi
        echo "step=test message sent from {$server->name}: check your phone"
        SH;
    }

    /**
     * A test message, sent with the settings the server has (CONF), so it shows
     * what an alert would do: reach ntfy, with this topic. Changes nothing.
     */
    public static function test(): string
    {
        $conf = self::CONF;

        return self::PRELUDE.<<<SH
        if ! asroot test -r {$conf}; then echo "error=no login alerts on this server ({$conf} is missing): composer server alerts"; exit 1; fi
        if ! out=\$(asroot sh -c '. {$conf}; [ -n "\$NTFY_TOPIC" ] || { echo "no ntfy topic in {$conf}"; exit 1; }; curl -fsS -m 10 -H "Title: Test from \$NAME" -H "Tags: test_tube" -d "A test message from \$NAME (\$(hostname)) at \$(date "+%Y-%m-%d %H:%M %Z"). Login alerts reach you." "\$NTFY_URL/\$NTFY_TOPIC" >/dev/null' 2>&1); then
          echo "error=the test message wasn't sent: \$(echo \$out | head -c 300)"; exit 1
        fi
        echo "step=test message sent"
        SH;
    }

    /** The user the live test tries to log in as: it doesn't exist, so the login fails. */
    public const CHECK_USER = 'server-kit-check';

    /**
     * Before the live failed-login test: prints client= (this connection's address)
     * and total= (failures the failed-login jail has counted). The address is let go
     * from that jail, so the test's failure sends a message even if one was sent
     * within the hour.
     */
    public static function failedLoginBefore(): string
    {
        $jail = self::JAIL;

        return self::PRELUDE.<<<SH
        if ! asroot fail2ban-client status {$jail} >/dev/null 2>&1; then echo "error=the fail2ban jail {$jail} isn't running: composer server alerts"; exit 1; fi
        client=\${SSH_CONNECTION%% *}
        echo "client=\$client"
        [ -n "\$client" ] && asroot fail2ban-client set {$jail} unbanip "\$client" >/dev/null 2>&1 || true
        echo "total=\$(asroot fail2ban-client status {$jail} | sed -n 's/.*Total failed:[[:space:]]*//p')"
        SH;
    }

    /** After the failed login: waits up to 20 seconds for the jail to count more than $before, then lets this address go. */
    public static function failedLoginAfter(int $before): string
    {
        $jail = self::JAIL;

        return self::PRELUDE.<<<SH
        for i in \$(seq 20); do
          total=\$(asroot fail2ban-client status {$jail} | sed -n 's/.*Total failed:[[:space:]]*//p')
          if [ "\${total:-0}" -gt {$before} ]; then
            echo "step=fail2ban saw the failed login: a 'Failed login' message is on its way"
            # Let this address go again once the message is out, so a real failure from it within the hour still sends one.
            sleep 3; client=\${SSH_CONNECTION%% *}; [ -n "\$client" ] && asroot fail2ban-client set {$jail} unbanip "\$client" >/dev/null 2>&1 || true
            exit 0
          fi
          sleep 1
        done
        echo "error=fail2ban didn't see the failed login within 20 seconds, so failed logins send no message. It may not be reading SSH's log: sudo fail2ban-client status {$jail}"; exit 1
        SH;
    }

    /** Take it all off the server. */
    public static function remove(): string
    {
        [$confPath, $seen] = [self::CONF, self::SEEN];

        return self::PRELUDE.self::pamOff()."\n".self::failedOff()."\n".<<<SH
        asroot rm -f {$confPath}
        asroot rm -rf {$seen}
        echo "step=login alerts off"
        SH;
    }

    /** Remove the PAM line and its script. */
    private static function pamOff(): string
    {
        [$scriptPath, $pam] = [self::SCRIPT, self::PAM];

        return <<<SH
        if grep -qF {$scriptPath} {$pam}; then
            asroot sed -i -e '/^# server-kit: a message on your phone when certain users log in/d' -e '\\#{$scriptPath}#d' {$pam}
          fi
          asroot rm -f {$scriptPath}
        SH;
    }

    /** Remove the failed-login jail, its action and script. */
    private static function failedOff(): string
    {
        [$failedPath, $actionFile, $jailFile] = [self::FAILED_SCRIPT, self::ACTION_FILE, self::JAIL_FILE];

        return <<<SH
        if [ -e {$jailFile} ]; then
            asroot rm -f {$jailFile} {$actionFile}
            asroot fail2ban-client reload >/dev/null 2>&1 || true
          fi
          asroot rm -f {$failedPath}
        SH;
    }

    /** For the health check: pam=yes|no, always=..., first=..., topic=yes, reach=ok|why (url=), usepam=yes|no, failed=yes|no. */
    public static function status(): string
    {
        [$scriptPath, $confPath, $pam, $jail] = [self::SCRIPT, self::CONF, self::PAM, self::JAIL];

        return <<<SH
        if grep -qF {$scriptPath} {$pam} 2>/dev/null && [ -x {$scriptPath} ]; then echo pam=yes; else echo pam=no; fi
        asroot sh -c 'if [ -r {$confPath} ]; then . {$confPath}; echo "always=\$ALWAYS"; echo "first=\$FIRST_TIME"; [ -n "\$NTFY_TOPIC" ] && echo topic=yes
          # Can this server reach ntfy? Its health address answers without sending a message.
          if out=\$(curl -fsS -m 5 -o /dev/null "\$NTFY_URL/v1/health" 2>&1); then echo reach=ok; else echo "reach=\$(echo \$out | head -c 200)"; echo "url=\$NTFY_URL"; fi
        fi' 2>&1
        echo "usepam=\$(asroot sshd -T 2>/dev/null | awk 'tolower(\$1)=="usepam" {print tolower(\$2)}')"
        if asroot fail2ban-client status {$jail} >/dev/null 2>&1; then echo failed=yes; else echo failed=no; fi
        SH;
    }
}
