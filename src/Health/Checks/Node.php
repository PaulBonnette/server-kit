<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

class Node extends Check
{
    public function name(): string
    {
        return 'node';
    }

    public function category(): string
    {
        return 'software';
    }

    public function applies(Server $server): bool
    {
        return $server->setting('standards.node') !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return 'command -v node >/dev/null && node --version || echo "NO-NODE"';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (str_contains($output->text, 'NO-NODE')) {
            return Result::fail('Node is not installed')->withHint("Run: composer server setup --server={$server->name}");
        }
        $version = ltrim(trim($output->text), 'v');
        $want = (string) $server->setting('standards.node');

        return (int) $version < (int) $want
            ? Result::fail("Node {$version} is older than {$want}")
            : Result::ok("Node {$version}");
    }
}
