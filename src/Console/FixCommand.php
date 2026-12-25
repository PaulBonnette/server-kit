<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\GitIgnore;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Health\Fixes;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\ServerFixes;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Check one server, then run the command for each problem that has one, asking
 * before every step, and check again. Problems no command fixes are only explained.
 */
class FixCommand extends Command
{
    /** Enter means no for these: they can't be undone, or can lock something out. */
    private const ASK_FIRST = ['app-key', 'app-keys', 'user'];

    use FirstServer;
    use InItsProject;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:fix
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--check=* : Only the problems of these checks, by name (e.g. firewall)}';

    protected $description = 'Fix what health finds on a server, asking before each step';

    public function handle(ServerRepository $servers, HealthRunner $runner, Ssh $ssh): int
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
            $results = array_intersect_key($report->results, array_flip($checks));
            [$shown, $warning, $apply] = $this->step($fix, $servers->find($server->name) ?? $server, $ssh, $results);
            $this->line("  <fg=cyan>Fix:</> {$shown}");
            if ($warning !== null) {
                $this->line("  <fg=yellow>{$warning}</>");
            }
            if (! $this->input->isInteractive()) {
                continue;
            }
            if (! $this->confirm('Run it now?', ! in_array($fix, self::ASK_FIRST, true))) {
                continue;
            }
            // Its own checks and questions still apply; the result is judged by checking again.
            $apply();
            array_push($ran, ...$checks);
            // Updates often bring a new kernel: look again.
            $fix === 'updates' && $ran[] = 'reboot';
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

    /**
     * @param  array<string, Result>  $results  the problems this step is for
     * @return array{0: string, 1: ?string, 2: \Closure}  what it does, what to know first, and doing it
     */
    private function step(string $fix, Server $server, Ssh $ssh, array $results): array
    {
        $name = $server->name;
        $artisan = fn (string $command, array $options, string $shown, ?string $warning = null) => [$shown, $warning, fn () => $this->call($command, $options)];
        $setup = fn (?string $only, ?string $warning) => $artisan(
            'server:setup',
            array_filter(['--server' => $name, '--only' => $only, '--no-upgrade' => true, '--no-reboot' => true, '--no-alerts' => true]),
            "composer server setup --server={$name}".($only ? " --only={$only}" : '').' --no-upgrade',
            $warning,
        );
        $remote = fn (string|\Closure $script, string $shown, ?string $warning = null, int $timeout = 120) => [
            $shown, $warning, function () use ($server, $ssh, $script, $timeout) {
                if ($this->remote($ssh, $server, is_string($script) ? $script : $script(), timeout: $timeout) !== null) {
                    $this->line('  <fg=green>✓</> done');
                }
            },
        ];

        return match ($fix) {
            'setup:base' => $setup('base', null),
            'setup:app' => $setup('app', 'Installs and configures what the app runs on: services may restart.'),
            'setup:firewall' => $setup('firewall', 'Changes the firewall. The rules are shown, a new SSH login is tested, and it is switched off again if that fails.'),
            'setup' => $setup(null, 'Setup asks about each part.'),
            'user' => $artisan('server:user', ['--server' => $name], "composer server user --server={$name}", 'Changes who can log in over SSH: keep this terminal open until a new login works.'),
            'deploy' => $artisan('server:deploy', ['--server' => $name], "composer server deploy --server={$name}", 'Puts your committed code on the server.'),
            'env' => $artisan('server:env', ['--server' => $name], "composer server env --server={$name}", 'Opens the server\'s .env in an editor: change the value named above.'),
            'backups' => $artisan('server:backups', ['--server' => $name], "composer server backups --server={$name}", 'Nightly database backups; it asks before changing your project.'),
            'restore-test' => $artisan('server:backups', ['--server' => $name, '--test-restore' => true], "composer server backups --server={$name} --test-restore", 'Restores your newest backup into a throwaway place on the server; nothing of yours is changed.'),
            'cache' => $artisan('server:cache', ['--server' => $name], "composer server cache --server={$name}"),
            'alerts' => $artisan('server:alerts', ['--server' => $name], "composer server alerts --server={$name}"),
            'hooks' => $artisan('server:hooks', ['action' => 'install'], 'composer server hooks install', 'Changes this computer, not the server.'),
            'env-set' => $this->setEnv($server, $ssh, array_merge(...array_values(array_map(fn (Result $r) => $r->env, $results)))),
            'env-copies' => $remote(DeployScripts::asUser(
                $server->app === 'python' ? PythonDeploy::user($server) : Provision::appUser($server),
                DeployScripts::removeEditorCopies($server->app === 'python' ? PythonDeploy::path($server) : (string) $server->path),
            ), 'delete the copies of .env an editor left in the app\'s folder'),
            'gitignore' => ['add the missing lines to the project\'s .gitignore', 'Changes this computer, not the server. Commit it afterwards.', function () use ($server) {
                $added = GitIgnore::of($server)?->add();
                $added === null ? $this->components->error('Couldn\'t write .gitignore: check you may write there.') : $this->line('  <fg=green>✓</> added: '.implode(', ', $added));
            }],
            'env-mode' => $remote(ServerFixes::envMode($server), "sudo chmod 640 {$server->path}/.env"),
            'app-key' => $remote(ServerFixes::appKey($server), 'php artisan key:generate', 'A new APP_KEY logs everyone out, and anything encrypted with the old one can no longer be read.'),
            'app-keys' => $remote(fn () => ServerFixes::removeAppKeys($server), "empty the app user's authorized_keys", 'Anything that logs in as the app user over SSH stops working.'),
            'restart' => $this->restart($server, $ssh, array_merge(...array_values(array_map(fn (Result $r) => $r->restart, $results)))),
            'updates' => $remote(ServerFixes::updates(), 'sudo apt-get update && sudo apt-get -y dist-upgrade', 'Services may restart. Changed config files are kept as they are. This can take several minutes.', 3600),
            'reboot' => ["reboot {$name} and wait for it", 'The site is down until the server is back, usually a minute or two.', fn () => $this->rebootAndWait($server, $ssh)],
            'backup-key' => ['make ~/.ssh/backup_ed25519 (if it isn\'t there), add it to the server and test it', 'Afterwards move the private file, ~/.ssh/backup_ed25519, somewhere safe that is not this computer.', fn () => $this->backupKey($server)],
        };
    }

    /** @param  array<string, string>  $env */
    private function setEnv(Server $server, Ssh $ssh, array $env): array
    {
        $shown = 'set in the server\'s .env: '.implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($env), $env));

        return [$shown, 'Only these lines change. The app uses them once its config cache is rebuilt, which follows.', function () use ($server, $ssh, $env) {
            if ($this->remote($ssh, $server, ServerFixes::setEnv($server, $env)) !== null) {
                $this->call('server:cache', ['--server' => $server->name]);
            }
        }];
    }

    /** @param  array<string, string>  $units */
    private function restart(Server $server, Ssh $ssh, array $units): array
    {
        $shown = implode(', ', array_map(fn ($unit, $verb) => "sudo systemctl {$verb} {$unit}", array_keys($units), $units));

        return [$shown, null, function () use ($server, $ssh, $units) {
            if ($this->remote($ssh, $server, ServerFixes::restart($units), timeout: 600) !== null) {
                $this->line('  <fg=green>✓</> done');
            }
        }];
    }

    private function backupKey(Server $server): void
    {
        $key = Access::expandHome('~/.ssh/backup_ed25519');
        if (! is_file("{$key}.pub")) {
            // Attached to the terminal: ssh-keygen asks for a passphrase itself.
            $process = proc_open(['ssh-keygen', '-t', 'ed25519', '-f', $key, '-C', 'backup'], [STDIN, STDOUT, STDERR], $pipes);
            if (! is_resource($process) || proc_close($process) !== 0 || ! is_file("{$key}.pub")) {
                $this->components->error('No key was made. Make one yourself: ssh-keygen -t ed25519 -f ~/.ssh/backup_ed25519, then run fix again.');

                return;
            }
        }
        $this->call('server:key', ['--server' => $server->name, '--add' => "{$key}.pub"]);
    }

    /** @param  array<string, Result>  $problems */
    private function byHand(array $problems): void
    {
        if ($problems === []) {
            return;
        }
        $this->newLine();
        $this->line('<options=bold>▸ No automatic fix</> (nothing is changed for these):');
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
