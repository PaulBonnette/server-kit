<?php

namespace PaulBonnette\ServerKit\Deploy;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Where a server's code comes from (SERVER_KIT_n_SOURCE in .env):
 *
 *   - nothing: this project's git remote 'origin' (a Laravel app deployed from its own project)
 *   - a git address (git@github.com:you/pi-sensor.git, https://github.com/you/pi-sensor): the server clones it
 *   - a folder on this computer (~/pi-sensor, /home/you/pi-sensor, ../pi-sensor): copied to the server with rsync
 */
final class Source
{
    private function __construct(
        public readonly string $kind,        // 'origin' | 'git' | 'folder'
        public readonly ?string $value,      // the address as written, or the folder as written
        private readonly ?GitRemote $remote = null,
        private readonly ?string $base = null,   // what a relative folder is relative to
    ) {}

    public static function origin(): self
    {
        return new self('origin', null);
    }

    public static function of(Server $server): self
    {
        $value = $server->setting('source');

        return $value === null || trim((string) $value) === '' ? self::origin() : self::parse((string) $value);
    }

    /** @throws InvalidArgumentException for something that is neither a folder nor a git address */
    public static function parse(string $value, ?string $base = null): self
    {
        $value = trim($value);
        // The old way, a site's port at the end of the source: not read at all. The port belongs on the URL.
        if (preg_match('/:(\d{1,5})$/', $value, $m)) {
            throw new InvalidArgumentException("'{$value}' ends with a port (:{$m[1]}). A source has none: remove :{$m[1]} from SERVER_KIT_n_SOURCE. The port a site answers on goes at the end of SERVER_KIT_n_URL (example.com:{$m[1]}).");
        }
        if (self::looksLikeFolder($value)) {
            return new self('folder', $value, null, $base);
        }
        $remote = GitRemote::parse($value);
        if ($remote === null) {
            throw new InvalidArgumentException("'{$value}' is neither a git address (git@github.com:owner/project.git) nor a folder on this computer (~/project, /home/you/project).");
        }

        return new self('git', $value, $remote, null);
    }

    private static function looksLikeFolder(string $value): bool
    {
        return str_starts_with($value, '/') || str_starts_with($value, '~') || str_starts_with($value, './') || str_starts_with($value, '../') || $value === '.';
    }

    public function isFolder(): bool
    {
        return $this->kind === 'folder';
    }

    public function isGit(): bool
    {
        return $this->kind === 'git';
    }

    public function isOrigin(): bool
    {
        return $this->kind === 'origin';
    }

    public function remote(): ?GitRemote
    {
        return $this->remote;
    }

    /** The folder on this computer, ~ and relative paths resolved; null unless this is a folder. */
    public function folder(?string $base = null): ?string
    {
        if (! $this->isFolder()) {
            return null;
        }
        $path = (string) $this->value;
        if (str_starts_with($path, '~')) {
            $path = (getenv('HOME') ?: ($_SERVER['HOME'] ?? '')).substr($path, 1);
        } elseif (! str_starts_with($path, '/')) {
            $path = rtrim($base ?? $this->base ?? (string) getcwd(), '/').'/'.$path;
        }
        $real = realpath($path);

        return $real !== false ? $real : rtrim($path, '/');
    }

    /** The project's name: the repository's (pi-sensor) or the folder's. Null for the project's own origin. */
    public function project(?string $base = null): ?string
    {
        return match ($this->kind) {
            'git' => $this->remote?->project(),
            'folder' => basename((string) $this->folder($base)),
            default => null,
        };
    }

    /** One line for messages: where the code comes from. */
    public function describe(?string $base = null): string
    {
        return match ($this->kind) {
            'git' => $this->remote?->name() ?? (string) $this->value,
            'folder' => (string) $this->folder($base).' on this computer',
            default => "this project's git remote 'origin'",
        };
    }
}
