<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

class Composer extends Check
{
    public function name(): string { return 'composer'; }

    public function category(): string { return 'software'; }

    public function applies(Server $server): bool
    {
        return (bool) $server->setting('standards.composer', true);
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return 'command -v composer >/dev/null && composer --version --no-ansi 2>/dev/null | head -1 || echo "NO-COMPOSER"';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (str_contains($output->text, 'NO-COMPOSER') || trim($output->text) === '') {
            return Result::fail('Composer is not installed')->withHint("Run: composer server setup --server={$server->name}");
        }
        preg_match('/Composer (?:version )?(\S+)/', $output->text, $m);

        return Result::ok('Composer '.($m[1] ?? 'installed'));
    }
}
