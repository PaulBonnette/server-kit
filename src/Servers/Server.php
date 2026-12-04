<?php

namespace PaulBonnette\ServerKit\Servers;

/**
 * One server, with the settings that apply to it (config + role + server overrides).
 */
final class Server
{
    /**
     * @param  list<string>  $tags
     * @param  array<string, mixed>  $config  resolved server-kit config for this server
     */
    public function __construct(
        public readonly string $name,
        public readonly string $host,
        public readonly ?string $user = null,
        public readonly int $port = 22,
        public readonly ?string $path = null,
        public readonly ?string $url = null,
        public readonly string $role = 'laravel',
        public readonly array $tags = [],
        public readonly ?string $identity = null,
        public readonly array $config = [],
        public readonly string $branch = 'main',   // the branch deploy puts on it
    ) {}

    /** user@host, or host when no user is set. */
    public function destination(): string
    {
        return $this->user ? "{$this->user}@{$this->host}" : $this->host;
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    public function hasTag(string $tag): bool
    {
        return in_array($tag, $this->tags, true);
    }

    public function withUser(string $user): self
    {
        return new self(
            $this->name, $this->host, $user, $this->port, $this->path,
            $this->url, $this->role, $this->tags, $this->identity, $this->config, $this->branch,
        );
    }

    public function withIdentity(?string $identity): self
    {
        return new self(
            $this->name, $this->host, $this->user, $this->port, $this->path,
            $this->url, $this->role, $this->tags, $identity, $this->config, $this->branch,
        );
    }

    public function withConfig(array $config): self
    {
        return new self(
            $this->name, $this->host, $this->user, $this->port, $this->path,
            $this->url, $this->role, $this->tags, $this->identity, $config, $this->branch,
        );
    }
}
