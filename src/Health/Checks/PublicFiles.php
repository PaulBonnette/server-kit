<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Part of leaked-secrets. Nothing private in the app's public/ folder: the web server hands out
 * anything in it to whoever asks for its name, and bots guess names
 * (site-backup.zip, dump.sql…). exposed asks the site for names it knows;
 * this looks in the folder itself, so a name no one would guess is found too.
 * public/build (the front end deploy puts there) and public/storage (the
 * app's uploads, a link) are left out.
 */
class PublicFiles extends Check
{
    /** File names that must never be in public/ (find -iname patterns). */
    public const PATTERNS = [
        // data: dumps, databases, archives
        '*.sql', '*.sql.gz', '*.sqlite', '*.sqlite3', '*.db', '*.zip', '*.tar', '*.tar.gz', '*.tgz', '*.7z', '*.rar',
        // leftovers: backups and editor copies
        '*.bak', '*.old', '*.orig', '*.save', '*.sw[k-p]', '*~', '#*#', '*.kate-swp',
        // settings, passwords and keys
        '.env*', 'auth.json', '*.pem', '*.key', 'id_rsa*', 'id_ed25519*',
        // logs, versions and the server's setup
        '*.log', 'composer.lock', 'phpinfo*.php', 'info.php',
    ];

    public function name(): string
    {
        return 'public-files';
    }

    public function category(): string
    {
        return 'security';
    }

    public function group(): string
    {
        return 'website';
    }

    public function applies(Server $server): bool
    {
        return $server->app === 'laravel' && $server->path !== null;
    }

    public function advice(Server $server): ?string
    {
        return 'Move those files out of public/ (or delete them), and change any password they held';
    }

    public function command(Server $server): ?string
    {
        $path = self::arg((string) $server->path);
        $names = implode(' -o ', array_map(fn ($p) => '-iname '.self::arg($p), self::PATTERNS));

        return <<<SH
        d={$path}
        [ -d "\$d/current/public" ] && d="\$d/current"
        if ! asroot test -d "\$d/public"; then echo "public=none"; exit 0; fi
        echo "public=\$d/public"
        asroot find "\$d/public" -maxdepth 6 \\( -path "\$d/public/build" -o -path "\$d/public/storage" \\) -prune -o \\
          \\( -type d -name .git -printf 'file=%P/\\n' -prune \\) -o \\
          \\( \\( -type f -o -type l \\) \\( {$names} \\) -printf 'file=%P\\n' \\) 2>/dev/null | head -20
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        if (($p['public'] ?? '') === 'none') {
            return Result::skip('no public/ folder yet (nothing deployed)');
        }
        if (! isset($p['public'])) {
            return Result::warn('could not look in public/');
        }

        $files = array_values(array_map(fn ($l) => substr($l, 5), array_filter($output->lines(), fn ($l) => str_starts_with($l, 'file='))));
        if ($files !== []) {
            return Result::fail('public/ has files anyone can download by name: '.implode(', ', array_slice($files, 0, 5)).(count($files) > 5 ? ', …' : ''), $files)
                ->withHint("Move them out of {$p['public']} (or delete them): bots guess names like these. If any held passwords or keys, change them.");
        }

        return Result::ok('public/: nothing private in it');
    }
}
