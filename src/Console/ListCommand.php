<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;

class ListCommand extends Command
{
    use FirstServer;
    protected $signature = 'server:list
        {--ping : Also check that each server answers over SSH}';

    protected $description = 'List the servers this project knows about';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $all = $servers->all();
        if ($all === []) {
            $this->components->warn('No servers configured. Add SERVER_KIT_1_ALIAS, SERVER_KIT_1_HOST and SERVER_KIT_1_USER to .env.');

            return self::FAILURE;
        }

        $reachable = [];
        $refusedNames = [];
        if ($this->option('ping')) {
            $processes = [];
            foreach ($all as $name => $server) {
                $processes[$name] = new Process($ssh->command($server, ['true']));
                $processes[$name]->setTimeout(20);
                $processes[$name]->start();
            }
            foreach ($processes as $name => $process) {
                $process->wait();
                $refused = $process->getExitCode() !== 0 && str_contains($process->getErrorOutput(), 'Permission denied');
                $refused && $refusedNames[] = $name;
                $reachable[$name] = $process->getExitCode() === 0 ? '<fg=green>✓ yes</>' : ($refused ? '<fg=red>✗ key refused</>' : '<fg=red>✗ no</>');
            }
        }

        $headers = ['Name', 'Type', 'Connect', 'Path', 'URL', 'Tags'];
        if ($reachable !== []) {
            $headers[] = 'SSH';
        }

        $this->table($headers, array_map(function (Server $s) use ($reachable) {
            $row = [
                $s->name,
                $s->type,
                $s->destination().($s->port !== 22 ? ":{$s->port}" : ''),
                $s->path ?? '',
                $s->url ?? '',
                implode(', ', $s->tags),
            ];
            if ($reachable !== []) {
                $row[] = $reachable[$s->name];
            }

            return $row;
        }, array_values($all)));

        foreach ($refusedNames as $name) {
            $this->components->warn("{$name} refuses your SSH key: this computer's key is not on the server. To install it: composer server setup --server={$name}");
        }

        return self::SUCCESS;
    }
}
