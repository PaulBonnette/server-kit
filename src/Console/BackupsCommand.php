<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Deploy\PreDeployChecks;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Offsite;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\ServerEnv;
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
    use OffersExcuse;
    use PicksFromLists;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:backups
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--offsite : Only set up the offsite copy (SFTP, S3 or DigitalOcean Spaces)}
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
        if ($server->app !== 'laravel' || $server->path === null) {
            $this->components->error("Backups are for Laravel servers, made by spatie/laravel-backup. {$server->name} is a {$server->type} server: it keeps nothing worth backing up, so it has no backup checks.");

            return self::FAILURE;
        }
        if (is_array($server->setting('backups')) || $server->setting('backups') === false) {
            $this->components->warn("'backups' in config/server-kit.php isn't used any more: spatie/laravel-backup is the only way server-kit makes and checks backups. Delete that line.");
        }
        if ($this->option('test-restore')) {
            return $this->testRestore($server, $ssh);
        }
        if ($this->option('offsite')) {
            return $this->offsite($server, $ssh);
        }

        $folder = Backups::folder($server);
        $installed = Backups::spatie($folder);
        $changed = false;
        if (! $installed) {
            if (($own = Backups::own($folder)) !== null) {
                $this->line("  <fg=yellow>!</> This project makes its own: {$own}. Installing this adds a second one: take yours out after.");
            }
            $do = ! $this->input->isInteractive() ? 'leave' : $this->pick("Backups for {$server->name}", [
                'leave' => 'Leave as is',
                'install' => 'Install '.Backups::PACKAGE.': a copy of the database and files every night',
                'excuse' => 'Excuse the error',
            ], $own === null ? 'install' : 'leave');
            if ($do === 'excuse') {
                return $this->excuse($server, 'backups');
            }
            if ($do === 'leave') {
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
                $this->line("    composer server deploy {$server->name} --commit-and-push");
                $this->line("    composer server backups {$server->name}");

                return self::SUCCESS;
            }
            $setup = ['--server' => $server->name, '--only' => 'app', '--no-upgrade' => true, '--no-reboot' => true, '--no-alerts' => true];
            if ($this->call('server:setup', $setup) !== self::SUCCESS || $this->call('server:deploy', ['--server' => $server->name, '--commit-and-push' => true]) !== self::SUCCESS) {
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

    private function backupNow(Server $server, Ssh $ssh, bool $ask = true): int
    {
        if ($ask && $this->input->isInteractive() && ! $this->confirm("Make a backup on {$server->name} now?", true)) {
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
                ? "The server doesn't have the backup package yet: composer server deploy {$server->name} --commit-and-push  (then: composer server backups {$server->name})"
                : "The backup failed: see above. If it names a missing program or PHP extension: composer server setup {$server->name} --only=app  (then: composer server backups {$server->name})");

            return self::FAILURE;
        }
        if (! $ask) {
            return self::SUCCESS;
        }
        $this->components->info("Backed up. These copies stay on {$server->name} until they are also copied offsite.");

        return Offsite::mode($server) === 'host' || $this->hasOffsite($server, $ssh) ? self::SUCCESS : $this->offsite($server, $ssh);
    }

    /** A copy of every backup on an SFTP server or S3-compatible storage: spatie sends it, from disks that read the server's .env. */
    private function offsite(Server $server, Ssh $ssh): int
    {
        if (Offsite::mode($server) === 'host') {
            $this->line("  Offsite copies are left to your host ('offsite' => 'host'). health reminds you to try restoring one.");

            return self::SUCCESS;
        }
        $folder = Backups::folder($server);
        if (! Backups::spatie($folder)) {
            $this->components->error("The backup package isn't in this project yet: composer server backups --server={$server->name}");

            return self::FAILURE;
        }
        if (! $this->input->isInteractive()) {
            $this->line("  Backups on {$server->name} also need a copy somewhere else. In a terminal: composer server backups --offsite --server={$server->name}");

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('  A backup that is only on the server is lost with the server. Keep a copy somewhere else:');
        $kind = $this->choice('Where do the copies go?', ['sftp' => 'An SFTP server (your own, or a storage box)', 's3' => 'S3-compatible storage (DigitalOcean Spaces, Amazon S3, Backblaze B2...)'], 'sftp');
        $kind = $kind === 's3' || str_starts_with((string) $kind, 'S3') ? 's3' : 'sftp';
        $ask = function (string $question, ?string $default = null, bool $secret = false): string {
            while (true) {
                $answer = trim((string) ($secret ? $this->secret($question) : $this->ask($question, $default)));
                if ($answer === '' && $default !== '') {
                    $this->components->warn('This one is needed.');
                } elseif (($problem = Offsite::valueProblem($answer)) !== null) {
                    $this->components->warn("{$problem}: try again.");
                } else {
                    return $answer;
                }
            }
        };

        if ($kind === 'sftp') {
            while (! preg_match('/^[A-Za-z0-9.:-]+$/', $host = $ask('SFTP server address (a name or IP)'))) {
                $this->components->warn('Just the address, like backup.example.com.');
            }
            $answers = ['host' => $host, 'user' => $ask('Its user'), 'port' => $ask('Port', '22'), 'root' => '/'.trim($ask('Folder on it for these backups', "backups/{$server->name}"), '/')];
        } else {
            $this->line('  Spaces: endpoint https://nyc3.digitaloceanspaces.com (your region), region nyc3. Amazon S3: leave the endpoint empty.');
            $answers = [
                'endpoint' => $ask('Endpoint (empty for Amazon S3)', ''),
                'region' => $ask('Region', ''),
                'bucket' => $ask('Bucket'),
                'access_key' => $ask('Access key'),
                'secret_key' => $ask('Secret key (not shown)', null, true),
            ];
        }

        if (! $this->prepareProject($server, $folder, $kind)) {
            return self::FAILURE;
        }

        if ($kind === 'sftp') {
            $made = $ssh->script($server, Offsite::sftpKey($server, $answers['host'], $answers['port']), 60);
            $made->run();
            $out = $made->getOutput();
            if (! $made->isSuccessful()) {
                preg_match('/^error=(.*)$/m', $out, $error);
                $this->components->error(($error[1] ?? (trim($made->getErrorOutput()) ?: 'The login key could not be made.'))." Then run again: composer server backups --offsite --server={$server->name}");

                return self::FAILURE;
            }
            $pairs = (new Output($out))->pairs();
            $answers['key'] = $pairs['key'];
            $answers['fingerprint'] = $pairs['fingerprint'];
            $this->newLine();
            $this->line("  Give this key to the SFTP server (add it to {$answers['user']}'s authorized_keys, or in your storage's control panel):");
            $this->newLine();
            $this->line('    '.$pairs['publickey']);
            $this->newLine();
            if (! $this->confirm('Added?', true)) {
                $this->line("  When it is: composer server backups --offsite --server={$server->name}");

                return self::FAILURE;
            }
        }

        $env = Offsite::env($kind, $answers);
        if ($this->remote($ssh, $server, ServerEnv::set($server, $env)) === null) {
            return self::FAILURE;
        }
        $this->line('  <fg=green>✓</> the login is in the server\'s .env, not in your project');
        if ($this->call('server:cache', ['--server' => $server->name]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->line('  Making a backup and copying it offsite...');
        if (($code = $this->backupNow($server, $ssh, false)) !== self::SUCCESS) {
            return $code;
        }
        $check = $ssh->script($server, Offsite::listCommand($server), 120);
        $check->run();
        $found = json_decode((new Output($check->getOutput()))->pairs()['offsite'] ?? '', true);
        if (! is_array($found) || isset($found['error']) || ($found['files'] ?? []) === []) {
            $this->components->error("The copy didn't arrive: ".($found['error'] ?? trim($check->getOutput()) ?: 'nothing is there').". Fix what it says (a wrong address, key or password), then: composer server backups --offsite --server={$server->name}");

            return self::FAILURE;
        }
        $this->components->info(count($found['files']).' copy'.(count($found['files']) === 1 ? '' : ' copies').' offsite now, and one more every night. Next, prove it restores: composer server backups --test-restore --server='.$server->name);

        return self::SUCCESS;
    }

    /**
     * The project changes the offsite disk needs, shown and agreed first: the Flysystem package, the two disks,
     * the backup destination, the .env.example lines; then on the server. False when it stops.
     */
    private function prepareProject(Server $server, string $folder, string $kind): bool
    {
        $package = Offsite::PACKAGES[$kind];
        $composer = json_decode((string) @file_get_contents("{$folder}/composer.json"), true);
        $needs = [];
        if (! isset($composer['require'][$package])) {
            $needs[] = "composer require {$package}";
        }
        $filesystems = (string) @file_get_contents("{$folder}/config/filesystems.php");
        $patchedFilesystems = Offsite::patchFilesystems($filesystems);
        if ($patchedFilesystems === null) {
            $this->components->error("config/filesystems.php isn't shaped like Laravel's, so server-kit can't add the disks. Add the 'backup-sftp' and 'backup-s3' disks yourself (see Backups in server-kit's README), then run again: composer server backups --offsite --server={$server->name}");

            return false;
        }
        $backup = (string) @file_get_contents("{$folder}/config/backup.php");
        $publish = $backup === '';
        $patchedBackup = null;
        if (! $publish) {
            $patchedBackup = Offsite::patchBackupConfig($backup);
            if ($patchedBackup === null) {
                $this->components->error("config/backup.php has been changed by hand, so server-kit can't add the offsite disk. In destination.disks, add: ...(env('BACKUP_OFFSITE') ? ['backup-'.env('BACKUP_OFFSITE')] : []), then run again: composer server backups --offsite --server={$server->name}");

                return false;
            }
        }
        $changes = array_filter([
            $needs[0] ?? null,
            $patchedFilesystems !== $filesystems ? 'config/filesystems.php: the disks backup-sftp and backup-s3 (they read BACKUP_* from .env)' : null,
            $publish ? 'config/backup.php: published from the package, with the offsite disk in its destination' : ($patchedBackup !== $backup ? 'config/backup.php: the offsite disk in its destination' : null),
            is_file("{$folder}/.env.example") && ! str_contains((string) file_get_contents("{$folder}/.env.example"), 'BACKUP_OFFSITE') ? '.env.example: the BACKUP_* names' : null,
        ]);
        if ($changes === []) {
            return true;
        }

        $this->newLine();
        $this->line('  This changes your project (on this computer):');
        foreach ($changes as $change) {
            $this->line("    - {$change}");
        }
        if (! $this->confirm('Go ahead?', true)) {
            $this->line('  Nothing was changed.');

            return false;
        }
        if (isset($needs[0]) && ! $this->local(['composer', 'require', $package, '--no-interaction'], $folder)) {
            $this->components->error("Composer could not install it: see above. Then run again: composer server backups --offsite --server={$server->name}");

            return false;
        }
        if ($patchedFilesystems !== $filesystems) {
            file_put_contents("{$folder}/config/filesystems.php", $patchedFilesystems);
        }
        if ($publish) {
            if (! $this->local(['php', 'artisan', 'vendor:publish', '--tag=backup-config', '--no-interaction'], $folder)
                || ($patchedBackup = Offsite::patchBackupConfig((string) @file_get_contents("{$folder}/config/backup.php"))) === null) {
                $this->components->error("The package's config couldn't be published and changed. Run php artisan vendor:publish --tag=backup-config, add ...(env('BACKUP_OFFSITE') ? ['backup-'.env('BACKUP_OFFSITE')] : []), to destination.disks, then run again: composer server backups --offsite --server={$server->name}");

                return false;
            }
        }
        file_put_contents("{$folder}/config/backup.php", $patchedBackup);
        if (is_file("{$folder}/.env.example") && ! str_contains((string) file_get_contents("{$folder}/.env.example"), 'BACKUP_OFFSITE')) {
            file_put_contents("{$folder}/.env.example", rtrim((string) file_get_contents("{$folder}/.env.example"))."\n".Offsite::exampleLines());
        }
        is_file("{$folder}/vendor/bin/pint") && $this->local(['vendor/bin/pint', 'config/filesystems.php', 'config/backup.php'], $folder);

        $this->newLine();
        if (! $this->confirm("Put it on {$server->name} now? (deploy, which shows the changes and asks before it commits)", true)) {
            $this->line("  To finish: composer server deploy {$server->name} --commit-and-push  (then: composer server backups --offsite --server={$server->name})");

            return false;
        }
        if ($this->call('server:deploy', ['--server' => $server->name, '--commit-and-push' => true]) !== self::SUCCESS) {
            $this->components->error("Not on {$server->name} yet. Fix what it says above, then: composer server backups --offsite --server={$server->name}");

            return false;
        }

        return true;
    }

    /** Take the newest backup (offsite when there is a copy there), check it restores, and write the result for health. */
    private function testRestore(Server $server, Ssh $ssh): int
    {
        if (Backups::settings($server) === null) {
            $this->components->error("{$server->name} has no backups to restore. composer server backups --server={$server->name}");

            return self::FAILURE;
        }
        $this->line('  Taking the newest backup (from offsite when there is a copy there) and restoring it into a throwaway place. Nothing of yours is touched...');

        $process = $ssh->script($server, Offsite::restoreTest($server), 600);
        $process->run();
        $pairs = (new Output($process->getOutput()))->pairs();
        $detail = $pairs['detail'] ?? (trim($process->getErrorOutput()) ?: 'no answer from the server');
        if (($pairs['result'] ?? '') !== 'ok') {
            $this->components->error("The restore failed: {$detail}\n  An unrestorable backup is no backup: put that right first. Make a fresh one: composer server backups --server={$server->name}");

            return self::FAILURE;
        }
        $this->components->info("Restored ({$pairs['file']}): {$detail}");
        if (($pairs['where'] ?? '') !== 'offsite') {
            $this->line("  That was the copy on {$server->name}. For the test to count against losing the server: composer server backups --offsite --server={$server->name}");
        }

        return self::SUCCESS;
    }

    /** Whether the app already sends its backups to an offsite disk. */
    private function hasOffsite(Server $server, Ssh $ssh): bool
    {
        $process = $ssh->script($server, Offsite::listCommand($server), 120);
        $process->run();
        $found = json_decode((new Output($process->getOutput()))->pairs()['offsite'] ?? '', true);

        return is_array($found) && ($found['disks'] ?? []) !== [];
    }
}
