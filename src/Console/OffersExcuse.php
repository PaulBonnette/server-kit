<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Servers\Server;

/** "Excuse the error" as a choice in a question that fixes a problem: it runs composer server excuse, and shows that it does. */
trait OffersExcuse
{
    private function excuse(Server $server, string $check): int
    {
        $this->line("  <fg=cyan>composer server excuse --server={$server->name} --check={$check}</>");
        config([ExcuseCommand::OFFERED => true]);
        try {
            return $this->call('server:excuse', ['--server' => $server->name, '--check' => $check]);
        } finally {
            config([ExcuseCommand::OFFERED => false]);
        }
    }
}
