<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Part of leaked-secrets. Copies of .env in the app's folder on the server, which hold its secrets: those an editor left there (deploy
 * deletes them) warn, and any other copy (.env.bak) fails when every user on the server can read it. Only names and
 * modes are read. Whether the website serves one is exposed's and public-files' job.
 */
class EnvCopies extends Check
{
    public function name(): string
    {
        return 'env-copies';
    }

    public function category(): string
    {
        return 'security';
    }

    public function group(): string
    {
        return 'app';
    }

    public function applies(Server $server): bool
    {
        return $server->app === 'python' || ($server->app === 'laravel' && $server->path !== null);
    }

    public function advice(Server $server): ?string
    {
        return "See what is there: composer server run {$server->name} -- sudo ls -la ".($server->app === 'python' ? PythonDeploy::path($server) : (string) $server->path);
    }

    public function command(Server $server): ?string
    {
        $path = self::arg($server->app === 'python' ? PythonDeploy::path($server) : (string) $server->path);

        return <<<SH
        d={$path}
        asroot test -d "\$d/current" && d="\$d/current"
        if ! asroot test -d "\$d"; then echo "folder=none"; exit 0; fi
        echo "folder=\$d"
        asroot find "\$d/" -maxdepth 1 -type f \\( -name '.env?*' -o -name '..env*' -o -name '#.env#' \\) ! -name .env.example -printf 'file=%m %f\\n' 2>/dev/null | head -20
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $folder = $output?->pairs()['folder'] ?? null;
        if ($folder === 'none') {
            return Result::skip('nothing deployed yet');
        }
        if ($folder === null) {
            return Result::warn('could not look in the app\'s folder');
        }
        $editor = $open = [];
        foreach ($output->lines() as $line) {
            if (! preg_match('/^file=(\d+) (.+)$/', $line, $m)) {
                continue;
            }
            if (array_filter(DeployScripts::EDITOR_COPIES, fn ($p) => fnmatch($p, $m[2])) !== []) {
                $editor[] = $m[2];
            } elseif (((int) substr($m[1], -1)) & 4) {
                $open[] = $m[2];
            }
        }
        $results = [];
        if ($open !== []) {
            $results[] = Result::fail('on the server: '.implode(', ', $open).', which every user there can read', $open)
                ->withHint("Delete it if you don't need it, or close it: composer server run {$server->name} -- ".self::onServer('chmod o=', $folder, $open));
        }
        if ($editor !== []) {
            $results[] = Result::warn('on the server: '.implode(', ', $editor).', left by an editor', $editor)
                ->withHint("Delete them: composer server run {$server->name} -- ".self::onServer('rm -f', $folder, $editor).'  (the next deploy does it too)');
        }

        return Result::worst($results, 'no copies of .env left by an editor');
    }

    /**
     * "sudo rm -f /var/www/site/.env.swp", to paste after "run NAME --". Names come from the server: one with anything
     * unusual in it is quoted for both shells it passes through, this computer's and the server's.
     *
     * @param  list<string>  $files
     */
    private static function onServer(string $do, string $folder, array $files): string
    {
        $paths = array_map(fn (string $file) => "{$folder}/{$file}", $files);
        if (preg_grep('~^[\w./@+#\~-]+$~D', $paths, PREG_GREP_INVERT) === []) {
            return "sudo {$do} ".implode(' ', $paths);
        }

        return escapeshellarg("sudo {$do} ".implode(' ', array_map('escapeshellarg', $paths)));
    }
}
