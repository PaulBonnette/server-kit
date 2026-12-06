<?php

namespace PaulBonnette\ServerKit\Setup;

/**
 * The systems server-kit works on: Ubuntu 26.04 or later, or Debian 13 or later
 * (Raspberry Pi OS is Debian). Nothing to configure: on anything older, or
 * anything else, setup and user stop before changing a thing, and the os
 * health check fails.
 */
final class SupportedOs
{
    /** /etc/os-release ID => the oldest VERSION_ID that's supported. */
    public const MINIMUM = ['ubuntu' => '26.04', 'debian' => '13', 'raspbian' => '13'];

    public const DESCRIBED = 'Ubuntu 26.04 or later, or Debian 13 or later (Raspberry Pi OS)';

    /** Null when server-kit works on it; otherwise why not, e.g. "Ubuntu 24.04 is older than 26.04". */
    public static function problem(string $id, string $version, string $pretty = ''): ?string
    {
        $id = strtolower(trim($id));
        $name = trim($pretty) !== '' ? trim($pretty) : trim("{$id} {$version}");
        $minimum = self::MINIMUM[$id] ?? null;

        if ($minimum === null) {
            return "{$name} isn't supported: server-kit needs ".self::DESCRIBED.'.';
        }
        if (! preg_match('/^\d+(\.\d+)*$/', trim($version)) || version_compare(trim($version), $minimum, '<')) {
            return "{$name} is too old: server-kit needs ".self::DESCRIBED.'.';
        }

        return null;
    }
}
