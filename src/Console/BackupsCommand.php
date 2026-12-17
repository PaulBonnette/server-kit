<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Offsite;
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
        {--server= : Server name}
        {--offsite : Only set up the offsite copy (an SFTP server or S3/Spaces)}
        {--test-restore : Restore the newest backup into a throwaway place and check it}';

    protected $description = 'Set up nightly database backups (spatie/laravel-backup), keep a copy offsite, and test a restore';

    private const SCHEDULE = [
        "Schedule::command('backup:clean --disable-notifications')->dailyAt('02:30');",
        "Schedule::command('backup:run --disable-notifications')->dailyAt('03:00');",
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
        if ($this->option('test-restore')) {
            return $this->testRestore($server, $ssh);
        }
        if (Backups::settings($server) !== null && ($this->option('offsite') || ! str_starts_with($server->type, 'laravel'))) {
            return $this->offsite($server, $ssh);
        }
        if (! str_starts_with($server->type, 'laravel') || $server->path === null) {
            $this->components->error("server-kit sets up database backups for Laravel apps only. For {$server->name}, name the folder your own backups go to in config/server-kit.php, and then it can keep a copy offsite: 'backups' => ['path' => '/var/backups/myapp']");

            return self::FAILURE;
        }

        $folder = Backups::folder($server);
        $installed = Backups::spatie($folder);
        if (! $installed && is_array($own = $server->setting('backups'))) {
            $path = (string) ($own['path'] ?? '');
            $path = str_starts_with($path, '/') ? $path : rtrim($server->path, '/')."/{$path}";
            $this->line("  {$server->name} has a backup job of its own, so nothing was changed. server-kit looks for its files in {$path}:");
            $this->line("    composer server run --server={$server->name} -- ls -lt ".escapeshellarg($path));

            return $this->offsite($server, $ssh);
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
        if (str_contains($code, 'backup:run --only-db')) {
            // An earlier server-kit backed up the database only: the files (uploads, .env, source) are part of it now.
            file_put_contents($routes, str_replace('backup:run --only-db', 'backup:run', $code));
            $this->line('  <fg=green>✓</> the nightly backup now includes your files too (uploads, .env, source), not only the database');
            $changed = true;
        } elseif ($code !== '' && ! str_contains($code, 'backup:run')) {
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
        php artisan backup:run --disable-notifications
        SH, 600);
        $process->run();
        $this->output->writeln(trim($process->getOutput().$process->getErrorOutput()), OutputInterface::OUTPUT_RAW);
        if (! $process->isSuccessful()) {
            $this->components->error($process->getExitCode() === 3
                ? "The server doesn't have the backup package yet: composer server deploy {$server->name} --commit, then composer server backups {$server->name}"
                : "The backup failed: see above. If it names a missing program or PHP extension: composer server setup {$server->name} --only=app, then composer server backups {$server->name}");

            return self::FAILURE;
        }
        $this->components->info("Backed up. These copies stay on {$server->name}: they don't protect against losing the server.");

        return $this->offsite($server, $ssh);
    }

    /** Copies of the backups on an SFTP server or S3-compatible storage: ask where, put it on the server, send the first one. */
    private function offsite(Server $server, Ssh $ssh): int
    {
        if (Offsite::mode($server) === 'host') {
            $this->line("  Offsite copies are left to your host ('offsite' => 'host'). health reminds you to try restoring one.");

            return self::SUCCESS;
        }
        if (! $this->input->isInteractive()) {
            $this->line("  Backups on {$server->name} also need a copy somewhere else. In a terminal: composer server backups --offsite --server={$server->name}");

            return self::SUCCESS;
        }
        $unit = Offsite::unit($server);
        $have = $ssh->script($server, 'sudo -n test -f '.escapeshellarg(Offsite::envFile($server)).' && echo yes || echo no', 30);
        $have->run();
        $exists = str_contains($have->getOutput(), 'yes');

        $this->newLine();
        if ($exists) {
            if (! $this->confirm('Offsite copies are already set up. Set them up again, with other storage or a new login?', false)) {
                return $this->finishOffsite($server, $ssh, null, null);
            }
        } else {
            $this->line('  A backup that is only on the server is lost with the server. Keep a copy somewhere else:');
        }

        $kind = $this->choice('Where do the copies go?', ['sftp' => 'An SFTP server (your own, or a storage box)', 's3' => 'S3-compatible storage (Amazon S3, DigitalOcean Spaces, Backblaze B2...)'], 'sftp');
        $kind = in_array($kind, ['sftp', 's3'], true) ? $kind : (str_starts_with($kind, 'S3') ? 's3' : 'sftp');
        $ask = function (string $question, ?string $default = null, bool $secret = false): string {
            while (true) {
                $answer = trim((string) ($secret ? $this->secret($question) : $this->ask($question, $default)));
                if ($answer !== '' || $default === '') {
                    $problem = Offsite::valueProblem($answer);
                    if ($problem === null) {
                        return $answer;
                    }
                    $this->components->warn("{$problem}: try again.");
                } else {
                    $this->components->warn('This one is needed.');
                }
            }
        };

        $sftp = null;
        if ($kind === 'sftp') {
            while (! preg_match('/^[A-Za-z0-9.:-]+$/', $host = $ask('SFTP server address (a name or IP)'))) {
                $this->components->warn('Just the address, like backup.example.com.');
            }
            $answers = [
                'host' => $host,
                'user' => $ask('Its user'),
                'port' => $ask('Port', '22'),
                'path' => $ask('Folder on it for these backups', "backups/{$server->name}"),
            ];
            $sftp = ['host' => $answers['host'], 'port' => $answers['port']];
        } else {
            $this->line('  Spaces: endpoint nyc3.digitaloceanspaces.com (your region), region nyc3. Amazon S3: leave the endpoint empty.');
            $answers = [
                'endpoint' => $ask('Endpoint (empty for Amazon S3)', ''),
                'region' => $ask('Region', ''),
                'access_key' => $ask('Access key'),
                'secret_key' => $ask('Secret key (not shown)', null, true),
                'path' => $ask('Bucket and folder', "my-backups/{$server->name}"),
            ];
        }

        $files = (string) (Backups::settings($server)['files'] ?? '');
        $env = Offsite::envText(Offsite::settings($server, $kind, $answers, $files === '' ? '*' : $files));

        return $this->finishOffsite($server, $ssh, $env, $sftp);
    }

    /** @param  ?array{host: string, port: string}  $sftp */
    private function finishOffsite(Server $server, Ssh $ssh, ?string $env, ?array $sftp): int
    {
        $process = $ssh->script($server, Offsite::install($server, $env, $sftp), 180);
        $process->run();
        $out = $process->getOutput();
        foreach (explode("\n", $out) as $line) {
            if (str_starts_with($line, 'step=')) {
                $this->line('  <fg=green>✓</> '.substr($line, 5));
            }
        }
        if (! $process->isSuccessful()) {
            preg_match('/^error=(.*)$/m', $out, $error);
            $this->components->error(($error[1] ?? trim($process->getErrorOutput()) ?: 'The offsite setup failed.')." Then run again: composer server backups --offsite --server={$server->name}");

            return self::FAILURE;
        }
        if ($sftp !== null && preg_match('/^publickey=(.*)$/m', $out, $key)) {
            $this->newLine();
            $this->line('  Give this key to the SFTP server (add it to that user\'s authorized_keys, or in your storage\'s control panel):');
            $this->newLine();
            $this->line('    '.$key[1]);
            $this->newLine();
            if (! $this->confirm('Added? Then it can be tested now.', true)) {
                $this->line("  When it is: composer server backups --offsite --server={$server->name}");

                return self::FAILURE;
            }
        }

        $script = escapeshellarg(Offsite::script($server));
        $user = escapeshellarg(\PaulBonnette\ServerKit\Setup\Provision::appUser($server));
        $test = $ssh->script($server, "sudo -n runuser -u {$user} -- {$script} test 2>&1", 90);
        $test->run();
        if (! $test->isSuccessful()) {
            $this->components->error('The storage did not accept the login: '.substr(trim($test->getOutput()), -300)."\n  Fix what it says (a wrong address, key or password), then: composer server backups --offsite --server={$server->name}");

            return self::FAILURE;
        }
        $this->line('  <fg=green>✓</> the storage accepts the login');

        $copy = $ssh->script($server, 'sudo -n systemctl start '.Offsite::unit($server).'.service 2>&1 || sudo -n journalctl -u '.Offsite::unit($server).' -n 15 --no-pager', 900);
        $copy->run();
        if (! $copy->isSuccessful()) {
            $this->components->error("The first copy failed:\n".trim($copy->getOutput())."\n  No backup yet? composer server backups --server={$server->name}, then again: composer server backups --offsite --server={$server->name}");

            return self::FAILURE;
        }
        $this->components->info('The newest backup is copied offsite, and again every night at 04:00. Next, prove it restores: composer server backups --test-restore --server='.$server->name);

        return self::SUCCESS;
    }

    /** Take the newest backup (offsite when there is a copy there), check it restores, and write the result for health. */
    private function testRestore(Server $server, Ssh $ssh): int
    {
        if (Backups::settings($server) === null) {
            $this->components->error("{$server->name} has no backups to restore. composer server backups --server={$server->name}");

            return self::FAILURE;
        }
        $exists = $ssh->script($server, 'sudo -n test -f '.escapeshellarg(Offsite::envFile($server)).' && echo yes || echo no', 30);
        $exists->run();
        $offsite = str_contains($exists->getOutput(), 'yes');
        $this->line($offsite
            ? '  Fetching the newest copy from offsite, and restoring it into a throwaway place (nothing of yours is touched)...'
            : "  There is no offsite copy, so the newest backup on {$server->name} is restored into a throwaway place (nothing of yours is touched)...");

        $process = $ssh->script($server, Offsite::restoreTest($server, $offsite), 600);
        $process->run();
        $pairs = (new \PaulBonnette\ServerKit\Health\Output($process->getOutput()))->pairs();
        $detail = $pairs['detail'] ?? trim($process->getErrorOutput()) ?: 'no answer from the server';
        if (($pairs['result'] ?? '') !== 'ok') {
            $this->components->error("The restore failed: {$detail}\n  An unrestorable backup is no backup: fix this first. Check the nightly job: composer server run --server={$server->name} -- sudo journalctl -u ".Offsite::unit($server).' -n 30');

            return self::FAILURE;
        }
        $this->components->info("Restored ({$pairs['file']}): {$detail}");
        if (! $offsite) {
            $this->line("  That was the copy on {$server->name}. For the test to count against losing the server: composer server backups --offsite --server={$server->name}");
        }

        return self::SUCCESS;
    }
}
