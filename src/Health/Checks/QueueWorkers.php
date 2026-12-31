<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\AppProcesses;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

class QueueWorkers extends Check
{
    public function name(): string
    {
        return 'queue';
    }

    public function category(): string
    {
        return 'laravel';
    }

    public function applies(Server $server): bool
    {
        return (int) $server->setting('app.queue_workers', 0) > 0;
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return AppProcesses::script($server)."ours '[a]rtisan (queue:work|horizon)' | grep -c . || true";
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $running = (int) trim($output->text);
        $want = (int) $server->setting('app.queue_workers', 0);

        return $running < $want
            ? Result::fail("{$running} queue worker".($running === 1 ? '' : 's')." running (expected {$want})")
                ->withHint("Run: composer server setup --server={$server->name}  (runs them as ".((string) $server->setting('app.user', 'deploy')).")\nCheck: composer server run --server={$server->name} -- systemctl status 'server-kit-queue-{$server->name}@*'")
            : Result::ok("{$running} queue worker".($running === 1 ? '' : 's').' running');
    }
}
