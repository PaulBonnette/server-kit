<?php

namespace PaulBonnette\ServerKit;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * When someone last sent a test message to the contact in security.txt, and whether it arrived. Only a person can know
 * that: server-kit asks (`composer server security-txt --test`) and keeps the answer on the server, so every computer
 * sees the same one. It belongs to the contact: another page or address needs a test of its own.
 */
final class ContactTest
{
    public const DEFAULT_DAYS = 30;

    /** How often; 1 day at least, else the standard (SERVER_KIT_CONTACT_TEST_DAYS in .env). */
    public static function days(Server $server): int
    {
        $days = (int) $server->setting('contact_test_days', self::DEFAULT_DAYS);

        return $days < 1 ? self::DEFAULT_DAYS : $days;
    }

    /** Named after the domain, so a server that gets another name keeps it. */
    public static function stamp(Server $server): string
    {
        return '/var/lib/server-kit/contact-test-'.preg_replace('/[^a-z0-9.-]/', '', strtolower((string) parse_url((string) $server->url, PHP_URL_HOST)));
    }

    /** Says now=, contact= (the first in the site's security.txt; none without a file), and ts=, result=, tested= of the last test. */
    public static function read(Server $server): string
    {
        $path = escapeshellarg((string) $server->path);
        $file = 'public'.SecurityTxt::PATH;
        $stamp = escapeshellarg(self::stamp($server));

        return <<<SH
        echo "now=\$(date +%s)"
        d={$path}; asroot test -d "\$d/current" && d="\$d/current"
        echo "contact=\$(asroot cat "\$d/{$file}" 2>/dev/null | tr -d '\\r' | sed -n 's/^[Cc]ontact:[[:space:]]*\\([^[:space:]]*\\).*/\\1/p' | head -1)"
        asroot cat {$stamp} 2>/dev/null || true
        SH;
    }

    public static function save(Server $server, string $contact, bool $arrived): string
    {
        $stamp = escapeshellarg(self::stamp($server));
        $contact = escapeshellarg($contact);
        $result = $arrived ? 'ok' : 'failed';

        return self::PRELUDE.<<<SH
        set -e
        asroot install -d -m 755 /var/lib/server-kit
        printf 'ts=%s\\nresult={$result}\\ntested=%s\\n' "\$(date +%s)" {$contact} | asroot tee {$stamp} >/dev/null
        asroot chmod 644 {$stamp}
        echo saved=yes
        SH;
    }

    /** For a script that isn't a health check: those have asroot already. */
    public const PRELUDE = <<<'SH'
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }

    SH;
}
