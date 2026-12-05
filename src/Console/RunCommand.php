<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;

class RunCommand extends Command
{
    use FirstServer;
    use Targets;

    protected $signature = 'server:run
        {words* : The command to run (with --server), or a server followed by the command}
        {--server=* : Server names or tags, or "all"; repeatable or comma-separated}
        {--tag=* : Only servers with this tag}';

    protected $help = <<<'HELP'
    Put the remote command after -- so its own options aren't read as ours:
      composer server run --server=all -- df -h /
      composer server run web -- uptime
    HELP;

    protected $description = 'Run one shell command on one or more servers, in parallel';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $words = $this->argument('words');
        $named = $this->targets();
        $all = $servers->all();
        $first = (string) ($words[0] ?? '');
        if ($named === [] && count($all) === 1 && ! isset($all[$first]) && $first !== 'all' && ! $all[array_key_first($all)]->hasTag($first)) {
            $targets = [self::onlyServer($this, $all)];   // every word is the command
        } else {
            $targets = $named !== [] ? $named : [array_shift($words)];
        }

        if ($words === []) {
            $this->components->error('No command given. Example: composer server run --server=all -- uptime');

            return self::FAILURE;
        }

        $selected = $servers->select($targets, $this->listOption('tag'));
        $command = implode(' ', $words);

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
