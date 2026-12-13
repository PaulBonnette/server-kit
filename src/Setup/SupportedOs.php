<?php

namespace PaulBonnette\ServerKit\Setup;

/**
 * The systems server-kit works on: Ubuntu 26.04 or later, or Debian 13 or later; a
 * Raspberry Pi (and a Python server): Debian 13 (trixie), 64-bit, only. Nothing to configure: on anything older, or
 * anything else, setup and user stop before changing a thing, and the os
 * health check fails.
 */
final class SupportedOs
{
    /** /etc/os-release ID => the oldest VERSION_ID that's supported. */
    public const MINIMUM = ['ubuntu' => '26.04', 'debian' => '13'];

    public const DESCRIBED = 'Ubuntu 26.04 or later, or Debian 13 or later';

    public const PI_DESCRIBED = 'Debian GNU/Linux 13 (trixie), 64-bit (aarch64)';

    /** Null when server-kit works on it; otherwise why not, e.g. "Ubuntu 24.04 is older than 26.04". */
    public static function problem(string $id, string $version, string $pretty = '', bool $pi = false, string $arch = ''): ?string
    {
        $id = strtolower(trim($id));
        $name = trim($pretty) !== '' ? trim($pretty) : trim("{$id} {$version}");
        if ($pi) {
            // $arch is what the system's packages are built for (dpkg): a 64-bit kernel under a 32-bit system doesn't count.
            if ($id === 'debian' && trim($version) === '13' && in_array(trim($arch), ['arm64', 'aarch64'], true)) {
                return null;
            }

            return trim("{$name} {$arch}")." isn't supported: a Pi needs ".self::PI_DESCRIBED.'. Flash the current 64-bit Raspberry Pi OS with Raspberry Pi Imager.';
        }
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
