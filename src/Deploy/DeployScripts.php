<?php

namespace PaulBonnette\ServerKit\Deploy;

/**
 * Shell scripts for `server:deploy`. They print key=value lines, `step=...` for
 * progress and `error=...` on failure, and run as the server user.
 */
final class DeployScripts
{
    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }

    SH;

    /**
     * Run $script as $user (the app user) instead of the login user, through
     * passwordless sudo. Null, or already logged in as $user: run it as is.
     */
    public static function asUser(?string $user, string $script): string
    {
        if ($user === null) {
            return $script;
        }
        $u = escapeshellarg($user);

        // The script is the heredoc: bash -s reads it, in the user's home folder.
        return <<<SH
        u={$u}
        cd /
        if [ "\$(id -un)" = "\$u" ]; then
          exec bash -c 'cd "\$HOME" && exec bash -s' <<'SERVER_KIT_AS_USER'
        {$script}
        SERVER_KIT_AS_USER
        else
          exec sudo -n -u "\$u" -H bash -c 'cd "\$HOME" && exec bash -s' <<'SERVER_KIT_AS_USER'
        {$script}
        SERVER_KIT_AS_USER
        fi
        SH;
    }

    /** Is the server set up, and what is in the app folder? Git is asked as $appUser, who owns the clone. */
    public static function probe(string $path, ?string $appUser = null): string
    {
        $dir = escapeshellarg($path);
        $git = $appUser === null ? 'git' : 'asapp git';
        $asapp = $appUser === null ? '' : 'asapp() { if [ "$(id -un)" = '.escapeshellarg($appUser).' ]; then "$@"; else sudo -n -u '.escapeshellarg($appUser).' -H "$@"; fi; }';

        return self::PRELUDE.$asapp."\n".<<<SH
        echo "user=\$(id -un)"
        echo "root=\$([ "\$(id -u)" = 0 ] && echo yes || echo no)"
        for tool in caddy nginx php git composer; do
          echo "has_\$tool=\$(command -v \$tool >/dev/null && echo yes || echo no)"
        done
        if [ ! -d {$dir} ]; then echo "folder=missing"
        elif [ -d {$dir}/.git ]; then echo "folder=clone"; echo "origin=\$({$git} -C {$dir} remote get-url origin 2>/dev/null || true)"
          echo "branch=\$({$git} -C {$dir} branch --show-current 2>/dev/null || true)"; echo "commit=\$({$git} -C {$dir} log -1 --format=%h 2>/dev/null || true)"
        elif [ -z "\$(ls -A {$dir})" ]; then echo "folder=empty"
        else echo "folder=other"
        fi
        SH;
    }

    /** Can the server read the repository at $url (without asking for a password)? */
    public static function canRead(string $url): string
    {
        $url = escapeshellarg($url);

        return <<<SH
        if GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND='ssh -o BatchMode=yes' git -c credential.helper= ls-remote {$url} HEAD >/dev/null 2>&1; then
          echo "read=yes"
        else
          echo "read=no"
        fi
        SH;
    }

    /**
     * A key for this repo only, an SSH alias that uses it, and the git host's
     * key in known_hosts (GitHub's is built in; other hosts are trusted on first use).
     */
    public static function deployKey(GitRemote $repo, string $comment): string
    {
        $key = escapeshellarg($repo->keyFile());
        $alias = $repo->alias();
        $host = escapeshellarg($repo->host);
        $comment = escapeshellarg($comment);
        $known = $repo->isGitHub()
            ? 'grep -qxF '.escapeshellarg(GitRemote::GITHUB_HOST_KEY).' ~/.ssh/known_hosts || echo '.escapeshellarg(GitRemote::GITHUB_HOST_KEY).' >> ~/.ssh/known_hosts'
            : "ssh-keygen -F {$host} >/dev/null || ssh-keyscan -t ed25519 {$host} 2>/dev/null >> ~/.ssh/known_hosts";

        return self::PRELUDE.<<<SH
        mkdir -p ~/.ssh && chmod 700 ~/.ssh
        touch ~/.ssh/config ~/.ssh/known_hosts && chmod 600 ~/.ssh/config
        key="\$HOME/.ssh/"{$key}
        if [ ! -f "\$key" ]; then ssh-keygen -q -t ed25519 -N '' -C {$comment} -f "\$key"; echo "step=key made"; fi
        if ! grep -qx 'Host {$alias}' ~/.ssh/config; then
          printf '\\nHost %s\\n  HostName %s\\n  User git\\n  IdentityFile %s\\n  IdentitiesOnly yes\\n' '{$alias}' {$host} "\$key" >> ~/.ssh/config
        fi
        {$known}
        echo "pubkey=\$(cat "\$key.pub")"
        SH;
    }

    /** Make the app folder if it's missing: owned by $owner (default: the login user), group www-data. */
    public static function folder(string $path, ?string $owner = null): string
    {
        $dir = escapeshellarg($path);
        $who = $owner === null ? '"$(id -un)"' : escapeshellarg($owner);

        return self::PRELUDE.<<<SH
        if [ ! -d {$dir} ]; then
          asroot mkdir -p {$dir}
          asroot chown {$who}:www-data {$dir} 2>/dev/null || asroot chown {$who} {$dir}
          asroot chmod 2775 {$dir}
          echo "step=made {$path}"
        fi
        SH;
    }

    public static function cloneInto(string $url, string $path, string $branch = 'main'): string
    {
        $dir = escapeshellarg($path);
        $url = escapeshellarg($url);
        $branch = escapeshellarg($branch);

        return self::PRELUDE.<<<SH
        cd {$dir}
        GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND='ssh -o BatchMode=yes' git clone -q --branch {$branch} {$url} .
        echo "step=cloned (\$(git log -1 --format='%h %s' | cut -c1-60))"
        SH;
    }
}
