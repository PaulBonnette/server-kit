<?php

namespace PaulBonnette\ServerKit\Servers;

/**
 * One server, with the settings that apply to it (the config, with its type's).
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
        public readonly string $app = 'laravel',   // its type's app: laravel, python or none
        public readonly array $tags = [],
        public readonly ?string $identity = null,
        public readonly array $config = [],
        public readonly string $branch = 'main',   // the branch deploy puts on it
        public readonly string $type = 'laravel-caddy',   // from 'types' in the config
        public readonly bool $supported = true,            // false: a planned type that setup and deploy refuse
    ) {}

    /**
     * Why $alias can't name a server, or null. Lowercase letters and digits,
     * starting with a letter: it also names the app's database, and
     * "{alias}_user" its user (32 characters at most, MySQL's limit).
     */
    public static function aliasProblem(string $alias): ?string
    {
        if (! preg_match('/^[a-z][a-z0-9]{0,26}$/', $alias)) {
            return "{$alias}: use lowercase letters and digits, starting with a letter (27 at most).";
        }

        return $alias === 'all' ? 'all is taken (it means every server).' : null;
    }

    /** The app's database: named after the alias. */
    public function database(): string
    {
        return $this->name;
    }

    /** The app's database user: "{alias}_user". */
    public function databaseUser(): string
    {
        return "{$this->name}_user";
    }

    /** user@host, or host when no user is set. */
    public function destination(): string
    {
        return $this->user ? "{$this->user}@{$this->host}" : $this->host;
    }

    /** As `list` and `health --list` show it: user@host, with the port when it isn't 22. */
    public function address(): string
    {
        return $this->destination().($this->port !== 22 ? ":{$this->port}" : '');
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
            $this->url, $this->app, $this->tags, $this->identity, $this->config, $this->branch, $this->type, $this->supported,
        );
    }

    public function withIdentity(?string $identity): self
    {
        return new self(
            $this->name, $this->host, $this->user, $this->port, $this->path,
            $this->url, $this->app, $this->tags, $identity, $this->config, $this->branch, $this->type, $this->supported,
        );
    }

    public function withConfig(array $config): self
    {
        return new self(
            $this->name, $this->host, $this->user, $this->port, $this->path,
            $this->url, $this->app, $this->tags, $this->identity, $config, $this->branch, $this->type, $this->supported,
        );
    }
}
