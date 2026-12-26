<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * A Python project's .env on the server has no blank value that the .env on this
 * computer fills. Deploy makes the server's from .env.example, so an address or a
 * token left blank there goes unnoticed: the programs run and quietly do nothing.
 * Only the names of the blank values are read, on both sides.
 */
class EnvValues extends Check
{
    public function name(): string
    {
        return 'env';
    }

    public function category(): string
    {
        return 'python';
    }

    public function applies(Server $server): bool
    {
        return $server->app === 'python' && $server->path !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Edit it: composer server env --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        $path = self::arg((string) $server->path);

        return <<<SH
        d={$path}
        if ! asroot test -f "\$d/.env"; then echo "env=none"; exit 0; fi
        echo "env=read"
        asroot sed -nE "s/^[[:space:]]*(export[[:space:]]+)?([A-Za-z_][A-Za-z0-9_]*)=[[:space:]]*(\"\"|'')?[[:space:]]*(#.*)?\\r?\$/blank=\\2/p" "\$d/.env"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (($output->pairs()['env'] ?? '') !== 'read') {
            return Result::skip('no .env on the server yet: composer server deploy '.$server->name);
        }
        // The project's folder here: the one whose .env lists this server.
        $file = ((string) $server->setting('home', '') ?: Project::path()).'/.env';
        if (! is_file($file)) {
            return Result::skip("no {$file} on this computer to compare with");
        }
        try {
            $here = Dotenv::parse((string) file_get_contents($file));
        } catch (InvalidFileException $e) {
            return Result::warn("can't read {$file}: {$e->getMessage()}")->withHint("Fix that line in {$file}");
        }

        $blank = [];
        foreach ($output->lines() as $line) {
            if (str_starts_with($line, 'blank=')) {
                $key = substr($line, 6);
                if (! str_starts_with($key, 'SERVER_KIT_') && (string) ($here[$key] ?? '') !== '') {
                    $blank[] = $key;
                }
            }
        }
        if ($blank === []) {
            return Result::ok('nothing blank on the server that this computer\'s .env fills');
        }

        return Result::warn(implode(', ', $blank).' blank in the server\'s .env, but set in '.$file)
            ->withHint("Fill them in: composer server env {$server->name}  (restarts its programs)");
    }
}
