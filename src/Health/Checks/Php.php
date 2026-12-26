<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** PHP CLI version is at least standards.php.version and has the required extensions. */
class Php extends Check
{
    public function name(): string
    {
        return 'php';
    }

    public function category(): string
    {
        return 'software';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return 'if ! command -v php >/dev/null; then echo "NO-PHP"; exit 0; fi; echo "version=$(php -r "echo PHP_VERSION;")"; php -m | grep -v "^\[" | sed "s/^/ext=/"';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (str_contains($output->text, 'NO-PHP')) {
            return Result::fail('PHP is not installed')->withHint("Run: composer server setup --server={$server->name}");
        }

        $version = $output->pairs()['version'] ?? '';
        $have = array_map(
            fn ($l) => strtolower(trim(substr($l, 4))),
            array_filter($output->lines(), fn ($l) => str_starts_with($l, 'ext=')),
        );

        $problems = [];
        $want = (string) $server->setting('standards.php.version', '');
        if ($want !== '' && version_compare($version, $want, '<')) {
            $problems[] = Result::fail("PHP {$version} is older than {$want}");
        }

        $missing = array_values(array_diff(
            array_map('strtolower', (array) $server->setting('standards.php.extensions', [])),
            $have,
        ));
        if ($missing !== []) {
            $problems[] = Result::fail('missing extensions: '.implode(', ', $missing));
        }

        return Result::worst($problems, "PHP {$version}, ".count($have).' extensions');
    }
}
