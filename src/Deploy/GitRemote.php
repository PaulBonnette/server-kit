<?php

namespace PaulBonnette\ServerKit\Deploy;

/**
 * The project's git remote (origin): where the server gets the code from.
 */
final class GitRemote
{
    /** GitHub's SSH host key (https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/githubs-ssh-key-fingerprints). */
    public const GITHUB_HOST_KEY = 'github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';

    public function __construct(
        public readonly string $host,   // github.com
        public readonly string $path,   // owner/repo
    ) {}

    /** From `git remote get-url origin`: git@host:owner/repo.git, ssh://git@host/owner/repo, https://host/owner/repo.git */
    public static function parse(string $url): ?self
    {
        $url = trim($url);
        $patterns = [
            '#^[\w.-]+@([\w.-]+):(?!//)/?(.+?)(?:\.git)?/?$#',          // git@github.com:owner/repo.git
            '#^ssh://(?:[\w.-]+@)?([\w.-]+)(?::\d+)?/(.+?)(?:\.git)?/?$#',  // ssh://git@github.com/owner/repo
            '#^https?://(?:[^@/]+@)?([\w.-]+)(?::\d+)?/(.+?)(?:\.git)?/?$#', // https://github.com/owner/repo.git
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $url, $m) && str_contains($m[2], '/')) {
                return new self(strtolower($m[1]), $m[2]);
            }
        }

        return null;
    }

    /** The project's name on the host: owner/pi-sensor → pi-sensor. */
    public function project(): string
    {
        return basename($this->path);
    }

    public function name(): string
    {
        return "{$this->host}/{$this->path}";
    }

    public function httpsUrl(): string
    {
        return "https://{$this->host}/{$this->path}.git";
    }

    /** SSH alias for this repo on the server: one deploy key per repo, so one alias per repo. */
    public function alias(): string
    {
        return 'repo-'.$this->slug();
    }

    public function sshUrl(): string
    {
        return "git@{$this->alias()}:{$this->path}.git";
    }

    /** Key file name on the server, in ~/.ssh. */
    public function keyFile(): string
    {
        return 'deploy_'.$this->slug();
    }

    /** Where to paste a deploy key by hand, for the hosts we know. */
    public function keysPage(): ?string
    {
        return match ($this->host) {
            'github.com' => "https://github.com/{$this->path}/settings/keys/new",
            'gitlab.com' => "https://gitlab.com/{$this->path}/-/settings/repository#js-deploy-keys-settings",
            'bitbucket.org' => "https://bitbucket.org/{$this->path}/admin/access-keys/",
            default => null,
        };
    }

    public function isGitHub(): bool
    {
        return $this->host === 'github.com';
    }

    private function slug(): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($this->host.'-'.$this->path)), '-');
    }
}
