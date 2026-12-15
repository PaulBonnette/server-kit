<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Health\Fixes;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;

/**
 * Check one server, then run the command for each problem that has one, asking
 * before every step, and check again. Problems no command fixes are only explained.
 */
class FixCommand extends Command
{
    use FirstServer;
    use InItsProject;
    use Targets;

    protected $signature = 'server:fix
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--check=* : Only the problems of these checks, by name (e.g. firewall)}';

    protected $description = 'Fix what health finds on a server, asking before each step';

    public function handle(ServerRepository $servers, HealthRunner $runner): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'fix')) {
            return self::FAILURE;
        }
        if (($code = $this->inItsProject($server)) !== null) {
            return $code;
        }

        $this->line("Checking <options=bold>{$server->name}</> …");
        $report = $this->check($servers, $runner, $server, $this->listOption('check'));
        if (! $report->reachable) {
            $this->components->error("Can't check {$server->name}: {$report->error}");

            return self::FAILURE;
        }
        if ($report->problems() === []) {
            $this->components->info('No warnings or failures: nothing to fix.');

            return self::SUCCESS;
        }

        ['run' => $run, 'byHand' => $byHand] = Fixes::plan($report);
        $ran = [];
        foreach ($run as $fix => $checks) {
            $this->newLine();
            foreach (array_unique($checks) as $check) {
                $this->problem($check, $report->results[$check]);
            }
            [$command, $options, $shown, $warning] = $this->step($fix, $server);
            $this->line("  <fg=cyan>Fix:</> {$shown}");
            if ($warning !== null) {
                $this->line("  <fg=yellow>{$warning}</>");
            }
            if (! $this->input->isInteractive()) {
                continue;
            }
            if (! $this->confirm('Run it now?', false)) {
                continue;
            }
            // Its own checks and questions still apply; the result is judged by checking again.
            $this->call($command, $options);
            array_push($ran, ...$checks);
        }

        $this->byHand($byHand);

        if (! $this->input->isInteractive()) {
            $this->newLine();
            $this->line('Nothing was changed: run this in a terminal to be asked about each fix.');

            return self::FAILURE;
        }

        return $this->after($servers, $runner, $server, $report, array_values(array_unique($ran)));
    }

    /** @param  list<string>  $only */
    private function check(ServerRepository $servers, HealthRunner $runner, Server $server, array $only): ServerReport
    {
        // Read again: setup and user change what .env says about the server.
        $server = $servers->find($server->name) ?? $server;

        return $runner->run([$server->name => $server], [], $only)[$server->name];
    }

    private function problem(string $check, Result $result): void
    {
        $this->line("<fg={$result->status->color()}>{$result->status->symbol()}</> <options=bold>{$check}</>: {$result->message}");
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: string, 3: ?string}  artisan command, its options, what to type, what to know first */
    private function step(string $fix, Server $server): array
    {
        $name = $server->name;
        $setup = fn (?string $only, ?string $warning) => [
            'server:setup',
            array_filter(['--server' => $name, '--only' => $only, '--no-upgrade' => true, '--no-reboot' => true, '--no-alerts' => true]),
            "composer server setup --server={$name}".($only ? " --only={$only}" : '').' --no-upgrade',
            $warning,
        ];

        return match ($fix) {
            'setup:base' => $setup('base', null),
            'setup:app' => $setup('app', 'Installs and configures what the app runs on: services may restart.'),
            'setup:firewall' => $setup('firewall', 'Changes the firewall. The rules are shown, a new SSH login is tested, and it is switched off again if that fails.'),
            'setup' => $setup(null, 'Setup asks about each part.'),
            'user' => ['server:user', ['--server' => $name], "composer server user --server={$name}", 'Changes who can log in over SSH: keep this terminal open until a new login works.'],
            'deploy' => ['server:deploy', ['--server' => $name], "composer server deploy --server={$name}", 'Puts your committed code on the server.'],
            'env' => ['server:env', ['--server' => $name], "composer server env --server={$name}", 'Opens the server\'s .env in an editor: change the value named above.'],
            'cache' => ['server:cache', ['--server' => $name], "composer server cache --server={$name}", null],
            'alerts' => ['server:alerts', ['--server' => $name], "composer server alerts --server={$name}", null],
            'hooks' => ['server:hooks', ['action' => 'install'], 'composer server hooks install', 'Changes this computer, not the server.'],
        };
    }

    /** @param  array<string, Result>  $problems */
    private function byHand(array $problems): void
    {
        if ($problems === []) {
            return;
        }
        $this->newLine();
        $this->line('<options=bold>No automatic fix</> (nothing is changed for these):');
        foreach ($problems as $check => $result) {
            $this->problem($check, $result);
            foreach (explode("\n", (string) $result->hint) as $line) {
                $line === '' || $this->line("    <fg=cyan>→ {$line}</>");
            }
        }
    }

    /** @param  list<string>  $ran  the checks a fix was run for */
    private function after(ServerRepository $servers, HealthRunner $runner, Server $server, ServerReport $before, array $ran): int
    {
        if ($ran === []) {
            return $before->worst() === Status::Fail ? self::FAILURE : self::SUCCESS;
        }

        $this->newLine();
        $this->line('Checking again …');
        $now = $this->check($servers, $runner, $server, $ran);
        if (! $now->reachable) {
            $this->components->error("Can't check {$server->name} any more: {$now->error}");

            return self::FAILURE;
        }
        foreach ($ran as $check) {
            $result = $now->results[$check] ?? null;
            if ($result !== null && in_array($result->status, [Status::Warn, Status::Fail], true)) {
                $this->problem($check, $result);
            } else {
                $this->line("<fg=green>✓</> <options=bold>{$check}</>: fixed");
            }
        }

        return $now->worst() === Status::Fail ? self::FAILURE : self::SUCCESS;
    }
}
