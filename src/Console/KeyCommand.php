<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * List the login user's SSH keys, or add one (a backup key, a second laptop).
 *
 *   composer server key --server=production
 *   composer server key --server=production --add=~/.ssh/backup_ed25519.pub
 */
class KeyCommand extends Command
{
    use FirstServer;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:key
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--add= : Public key file (.pub) to add for the user server-kit logs in as}';

    protected $description = "List the login user's SSH keys, or add one (e.g. a backup key)";

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $target = $this->target('server-name');
        if ($target === null) {
            $this->components->error('Which server? Use --server=<name>.');

            return self::FAILURE;
        }
        $server = $servers->find($target);

        if ($file = $this->option('add')) {
            $key = Access::readPublicKey((string) $file);
            if ($this->remote($ssh, $server, Access::addKey($key)) === null) {
                return self::FAILURE;
            }

            $private = Access::expandHome(substr((string) $file, 0, -4));
            if (is_readable($private)) {
                $this->line("Testing a login with {$private}...");
                $test = $ssh->withOptions(['IdentitiesOnly' => 'yes', 'ControlMaster' => 'no', 'ControlPath' => 'none']);
                $out = $this->remote($test, $server->withIdentity($private), Access::whoami(), quiet: true);
                if ($out === null) {
                    $this->components->warn('That key could not log in (if it has a passphrase, add it to ssh-agent first and run composer server access).');
                } else {
                    $this->line('  <fg=green>✓</> the new key logs in'.(str_contains($out, 'sudo=ok') ? ', and sudo works' : ''));
                }
            }
            $this->line('Keep the private half of a backup key somewhere safe that is not this computer.');
            $this->newLine();
        }

        $out = $this->remote($ssh, $server, Access::listKeys(), quiet: true);
        if ($out === null) {
            $this->components->error("Can't read the keys on {$server->destination()}.");

            return self::FAILURE;
        }

        $pairs = self::pairs($out);
        $count = (int) ($pairs['count'] ?? 0);
        $this->line("<options=bold>{$server->name}</>: {$pairs['user']} has {$count} key".($count === 1 ? '' : 's'));
        foreach (preg_split('/\R/', $out) as $line) {
            if (str_starts_with($line, 'key=')) {
                $this->line('  '.substr($line, 4));
            }
        }
        if ($count === 1) {
            $this->components->warn('Only one key: lose it and you lose SSH. Add a backup with --add=<file>.pub');
        }

        return self::SUCCESS;
    }
}
