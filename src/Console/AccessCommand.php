<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;

/**
 * Prove you can still get in: a brand-new login to each server with your
 * usual key and with every backup key in security.backup_keys (or --key),
 * and that sudo works. Run it now and then (the ops project runs it weekly),
 * so a broken backup key is found long before you need it.
 */
class AccessCommand extends Command
{
    use FirstServer;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:access
        {servers?* : Server names (default: all)}
        {--server=* : Server name(s)}
        {--tag=* : Only servers with this tag}
        {--key=* : Also test this private key file}';

    protected $description = 'Test a fresh login (and sudo) to each server with your usual key and every backup key';

    public function handle(ServerRepository $repository, Ssh $ssh): int
    {
        Warning::show($this);

        $servers = $repository->select($this->targets('servers'), $this->listOption('tag'));
        if ($servers === []) {
            $this->components->warn('No servers matched.');

            return self::FAILURE;
        }

        $fresh = $ssh->withOptions(['ControlMaster' => 'no', 'ControlPath' => 'none']);
        $only = $fresh->withOptions(['IdentitiesOnly' => 'yes']);
        $extra = array_values(array_filter((array) $this->option('key')));

        // Start every login at once.
        $runs = [];
        $anyBackup = false;
        foreach ($servers as $server) {
            $keys = array_values(array_unique([...(array) $server->setting('security.backup_keys', []), ...$extra]));
            $anyBackup = $anyBackup || $keys !== [];

            $runs[] = [$server, 'usual login', $fresh->script($server, Access::whoami(), 30)];
            foreach ($keys as $key) {
                $path = Access::expandHome((string) $key);
                $runs[] = [$server, (string) $key, is_readable($path) ? $only->script($server->withIdentity($path), Access::whoami(), 30) : null];
            }
        }
        foreach ($runs as [, , $process]) {
            $process?->start();
        }

        $rows = [];
        $failed = false;
        foreach ($runs as [$server, $key, $process]) {
            [$login, $sudo] = $this->outcome($process);
            $failed = $failed || ! str_starts_with($login, '✓') || ! str_starts_with($sudo, '✓');
            $rows[] = [$server->name, $key, $login, $sudo];
        }

        $this->table(['Server', 'Key', 'Login', 'sudo'], $rows);

        if (! $anyBackup) {
            $this->components->warn('Only your usual login was tested. List your backup private keys in security.backup_keys (or pass --key=) to test them too.');
        }
        if ($failed) {
            $this->components->error("Some logins failed. Fix them while you still have a way in: composer server health (shows which) or composer server ssh NAME (tests one).");

            return self::FAILURE;
        }
        $this->components->info('Every key gets in.');

        return self::SUCCESS;
    }

    /** @return array{string, string} */
    private function outcome(?Process $process): array
    {
        if ($process === null) {
            return ['✗ key file not found on this computer', '–'];
        }

        $process->wait();
        $pairs = self::pairs($process->getOutput());

        if (! $process->isSuccessful() || ! isset($pairs['user'])) {
            $error = trim((string) preg_replace('/^Warning: Permanently added.*$/m', '', $process->getErrorOutput()));
            $error = $error === '' ? 'could not log in' : strtok($error, "\n");

            return ['✗ '.$error.(str_contains($error, 'ermission denied') ? ' (its passphrase is not in ssh-agent, or the key is not installed for this user: composer server setup --server=NAME)' : ''), '–'];
        }

        return ['✓ as '.$pairs['user'], ($pairs['sudo'] ?? '') === 'ok' ? '✓' : '✗ sudo asks for a password (server-kit needs it without one)'];
    }
}
