<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;

class RunCommand extends Command
{
    protected $signature = 'server:run
        {target : Server name, tag, or "all"}
        {remote* : Command to run (quote it)}
        {--tag=* : Only servers with this tag}';

    protected $description = 'Run one shell command on one or more servers, in parallel';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $selected = $servers->select([$this->argument('target')], $this->option('tag'));
        $command = implode(' ', $this->argument('remote'));

        $processes = [];
        foreach ($selected as $name => $server) {
            $processes[$name] = new Process($ssh->command($server, [$command]));
            $processes[$name]->setTimeout(300);
            $processes[$name]->start();
        }

        $failed = 0;
        foreach ($processes as $name => $process) {
            $process->wait();
            $ok = $process->getExitCode() === 0;
            $failed += $ok ? 0 : 1;

            $this->line(($ok ? '<fg=green>✓</>' : '<fg=red>✗</>')." <options=bold>{$name}</> <fg=gray>(exit {$process->getExitCode()})</>");
            foreach (preg_split('/\R/', rtrim($process->getOutput().$process->getErrorOutput())) as $line) {
                if ($line !== '') {
                    $this->line("  {$line}");
                }
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
