<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Deploy\PreDeployChecks;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Nightly database backups with spatie/laravel-backup: install it in this project and schedule it (asking first),
 * then make a backup on the server. A backup job of your own is left alone.
 */
class BackupsCommand extends Command
{
    use InItsProject;
    use Targets;

    protected $signature = 'server:backups
        {server-name? : Shortcut for --server}
        {--server= : Server name}';

    protected $description = 'Set up nightly database backups (spatie/laravel-backup) and make one now';

    private const SCHEDULE = [
        "Schedule::command('backup:clean --disable-notifications')->dailyAt('02:30');",
        "Schedule::command('backup:run --only-db --disable-notifications')->dailyAt('03:00');",
    ];

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'backups')) {
            return self::FAILURE;
        }
        if (($code = $this->inItsProject($server)) !== null) {
            return $code;
        }
        if (! str_starts_with($server->type, 'laravel') || $server->path === null) {
            $this->components->error("server-kit sets up backups for Laravel apps only. For {$server->name}, name the folder your own backups go to in config/server-kit.php: 'backups' => ['path' => '/var/backups/myapp']");

            return self::FAILURE;
        }

        $folder = Backups::folder($server);
        $installed = Backups::spatie($folder);
        if (! $installed && is_array($own = $server->setting('backups'))) {
            $path = (string) ($own['path'] ?? '');
            $path = str_starts_with($path, '/') ? $path : rtrim($server->path, '/')."/{$path}";
            $this->line("  {$server->name} has a backup job of its own, so nothing was changed. server-kit looks for its files in {$path}:");
            $this->line("    composer server run --server={$server->name} -- ls -lt ".escapeshellarg($path));

            return self::SUCCESS;
        }

        $changed = false;
        if (! $installed) {
            $this->line('  '.Backups::PACKAGE.' copies your database every night, and can send copies to S3 or DigitalOcean Spaces.');
            if (! $this->input->isInteractive() || ! $this->confirm('Install it in this project? (composer require, on this computer)', true)) {
                $this->line('  Nothing was changed. To set it up, run this in a terminal: composer server backups '.$server->name);

                return self::FAILURE;
            }
            if (! $this->local(['composer', 'require', Backups::PACKAGE, '--no-interaction'], $folder)) {
                $this->components->error('Composer could not install it: see above. Then run again: composer server backups '.$server->name);

                return self::FAILURE;
            }
            $changed = true;
        }

        $routes = "{$folder}/routes/console.php";
        $code = (string) @file_get_contents($routes);
        if ($code !== '' && ! str_contains($code, 'backup:run')) {
            file_put_contents($routes, self::scheduled($code));
            is_file("{$folder}/vendor/bin/pint") && $this->local(['vendor/bin/pint', 'routes/console.php'], $folder);
            $this->line('  <fg=green>✓</> scheduled in routes/console.php: cleanup at 02:30, backup at 03:00');
            $changed = true;
        }

        if ($changed) {
            $this->newLine();
            if (! $this->input->isInteractive() || ! $this->confirm("Put it on {$server->name} now? (installs what it needs, then deploy, which shows the changes and asks before it commits)", true)) {
                $this->line('  To finish:');
                $this->line("    composer server setup {$server->name} --only=app");
                $this->line("    composer server deploy {$server->name} --commit");
                $this->line("    composer server backups {$server->name}");

                return self::SUCCESS;
            }
            $setup = ['--server' => $server->name, '--only' => 'app', '--no-upgrade' => true, '--no-reboot' => true, '--no-alerts' => true];
            if ($this->call('server:setup', $setup) !== self::SUCCESS || $this->call('server:deploy', ['--server' => $server->name, '--commit' => true]) !== self::SUCCESS) {
                $this->components->error("Not on {$server->name} yet. Fix what it says above, then: composer server backups {$server->name}");

                return self::FAILURE;
            }
        }

        return $this->backupNow($server, $ssh);
    }

    /** routes/console.php with the two scheduled commands, and the import they need. */
    public static function scheduled(string $code): string
    {
        $import = 'use Illuminate\Support\Facades\Schedule;';
        if (! str_contains($code, $import)) {
            $code = preg_match('/^use [^\n]+;\n/m', $code)
                ? preg_replace('/^(use [^\n]+;\n)/m', "{$import}\n\$1", $code, 1)
                : preg_replace('/^<\?php\n/', "<?php\n\n{$import}\n", $code, 1);
        }

        return rtrim($code)."\n\n".implode("\n", self::SCHEDULE)."\n";
    }

    /** @param  list<string>  $command */
    private function local(array $command, string $folder): bool
    {
        $process = new Process($command, $folder, PreDeployChecks::cleanEnvironment(), null, 600);
        $process->run(fn (string $type, string $data) => $this->output->write($data, false, OutputInterface::OUTPUT_RAW));

        return $process->isSuccessful();
    }

    private function backupNow(Server $server, Ssh $ssh): int
    {
        if ($this->input->isInteractive() && ! $this->confirm("Make a backup on {$server->name} now?", true)) {
            $this->line('  The first one is made at 03:00.');

            return self::SUCCESS;
        }
        $app = escapeshellarg($server->path);
        $process = $ssh->script($server, <<<SH
        umask 007
        cd {$app}/current 2>/dev/null || cd {$app} || exit 1
        php artisan list --raw | grep -q '^backup:run' || { echo "server-kit: not deployed yet"; exit 3; }
        php artisan backup:run --only-db --disable-notifications
        SH, 600);
        $process->run();
        $this->output->writeln(trim($process->getOutput().$process->getErrorOutput()), OutputInterface::OUTPUT_RAW);
        if (! $process->isSuccessful()) {
            $this->components->error($process->getExitCode() === 3
                ? "The server doesn't have the backup package yet: composer server deploy {$server->name} --commit, then composer server backups {$server->name}"
                : "The backup failed: see above. If it names a missing program or PHP extension: composer server setup {$server->name} --only=app, then composer server backups {$server->name}");

            return self::FAILURE;
        }
        $this->components->info("Backed up. These copies stay on {$server->name}: they don't protect against losing the server (see Backups in server-kit's README).");

        return self::SUCCESS;
    }
}
