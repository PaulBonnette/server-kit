<?php

namespace PaulBonnette\ServerKit\Links;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Health\Probes;
use PaulBonnette\ServerKit\Servers\Server;

/** Broken links a project lets be: addresses on its own site that neither health nor links reports. In config/server-kit-links.json. */
final class Allowed
{
    public static function file(Server $server): string
    {
        return dirname(Probes::file($server)).'/server-kit-links.json';
    }

    /** @return list<string> */
    public static function all(Server $server): array
    {
        $file = self::file($server);
        if (! is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        $paths = is_array($data) ? ($data['allowed'] ?? null) : null;
        if (! is_array($paths) || array_filter($paths, fn ($p) => ! is_string($p)) !== []) {
            throw new InvalidArgumentException('config/server-kit-links.json isn\'t {"allowed": ["/address"]}: correct it, or delete it and allow the links again: composer server links '.$server->name.' --allow=/address');
        }

        return array_values($paths);
    }

    public static function has(Server $server, string $path): bool
    {
        return in_array(rawurldecode($path), array_map('rawurldecode', self::all($server)), true);
    }

    /**
     * @param  list<string>  $add
     * @param  list<string>  $remove
     */
    public static function change(Server $server, array $add, array $remove): void
    {
        $add = array_map(fn ($p) => self::path($server, $p), $add);
        $remove = array_map(fn ($p) => self::path($server, $p), $remove);
        $all = array_values(array_unique(array_diff([...self::all($server), ...$add], $remove)));
        sort($all);
        $file = self::file($server);
        if (@file_put_contents($file, json_encode(['allowed' => $all], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n") === false) {
            throw new InvalidArgumentException("Couldn't write {$file}: check you may write there.");
        }
    }

    /** /old-post, from that or from the whole address on this site; what follows ? or # doesn't count. */
    private static function path(Server $server, string $link): string
    {
        $site = rtrim((string) $server->url, '/');
        $path = $site !== '' && str_starts_with($link, "{$site}/") ? substr($link, strlen($site)) : $link;
        $path = (string) preg_replace('/[?#].*$/s', '', $path);
        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/\s/', $path)) {
            throw new InvalidArgumentException("'{$link}' isn't an address on {$server->name}'s site: write it as /old-post.");
        }

        return $path;
    }
}
