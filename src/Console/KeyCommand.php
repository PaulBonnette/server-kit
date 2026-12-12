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
        {--add= : Public key file (.pub) to add for the user server-kit logs in as}
        {--fix : If the login is refused, put this computer\'s public key on the server (via Windows ssh.exe on WSL, or the password)}';

    protected $description = "List the login user's SSH keys, or add one (e.g. a backup key)";

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null) {
            return self::FAILURE;
        }

        if ($this->option('fix')) {
            return $this->fix($server, $ssh);
        }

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

    /**
     * A key that was never installed (the Pi's Imager was run on Windows, so the Pi has the Windows key,
     * not this WSL one): find out it is refused, then add the key through a login that works.
     */
    private function fix(\PaulBonnette\ServerKit\Servers\Server $server, Ssh $ssh): int
    {
        $fresh = $ssh->withOptions(['ControlMaster' => 'no', 'ControlPath' => 'none', 'IdentitiesOnly' => 'no']);
        $probe = $fresh->script($server, Access::whoami(), 30);
        $probe->run();
        if ($probe->isSuccessful()) {
            $this->components->info("Your key already logs in to {$server->destination()}. Nothing to fix.");

            return self::SUCCESS;
        }

        $stderr = $probe->getErrorOutput();
        $methods = Access::methodsLeft($stderr);
        if ($methods === []) {
            $this->components->error("{$server->destination()}: ".\PaulBonnette\ServerKit\Ssh\SshError::explain($server, $stderr).' (this is not a missing key, so --fix cannot help)');

            return self::FAILURE;
        }
        $takesPassword = array_intersect($methods, ['password', 'keyboard-interactive']) !== [];
        $this->line("{$server->destination()} does not know this computer's SSH key, so it refuses the login.");
        $this->line('  A server only trusts the keys it was given. A Raspberry Pi set up with Raspberry Pi Imager on Windows was given the Windows key, not the key of WSL.');
        $this->line('  It '.($takesPassword ? 'also takes a password.' : 'accepts keys only (no password login).'));

        $file = $this->option('add') ? (string) $this->option('add') : Access::defaultPublicKeyFile($server->identity);
        if ($file === null) {
            $this->components->error('No public key found on this computer. Make one: ssh-keygen -t ed25519');

            return self::FAILURE;
        }
        $key = Access::readPublicKey($file);
        $this->line('This computer\'s key, which will be added: '.Access::expandHome($file));

        $script = Access::addKey($key);
        $done = false;

        // 1. WSL: Windows has its own ssh and its own keys, and Raspberry Pi Imager on Windows put that key on the Pi.
        if (Access::onWsl() && $this->windowsSshExists()) {
            $this->line('This is WSL, and Windows has a key the server already trusts. Logging in with Windows\' ssh.exe to add the WSL key (the Windows key stays; nothing is removed)...');
            $windows = new Ssh(['BatchMode' => 'yes', 'ConnectTimeout' => '15', 'StrictHostKeyChecking' => 'accept-new'], 'ssh.exe');
            $done = $this->remote($windows, $server->withIdentity(null), $script) !== null;
        }

        // 2. The server still takes a password: ssh asks for it here.
        if (! $done && $takesPassword) {
            $this->line('The server takes a password: ssh asks for it now.');
            $done = $ssh->withOptions(['PubkeyAuthentication' => 'no'])
                ->interactive($server, 'bash -c '.escapeshellarg($script)) === 0;
        }

        if (! $done) {
            $this->components->error('No way in from here. Put this line in ~/.ssh/authorized_keys of '.($server->user ?? 'the login user').' on the server (keyboard and screen on a Pi, or its console):');
            $this->line(trim((string) file_get_contents(Access::expandHome($file))));

            return self::FAILURE;
        }

        $check = $fresh->script($server, Access::whoami(), 30);
        $check->run();
        if (! $check->isSuccessful()) {
            $this->components->error('The key was added but the login still fails: '.trim(strtok($check->getErrorOutput(), "\n") ?: 'no reason given'));

            return self::FAILURE;
        }
        $this->components->info('Fixed: this computer\'s key is on '.$server->destination().' now, and the login works. Any key that was there before still works too.');

        return self::SUCCESS;
    }

    private function windowsSshExists(): bool
    {
        $which = new \Symfony\Component\Process\Process(['sh', '-c', 'command -v ssh.exe']);
        $which->run();

        return $which->isSuccessful();
    }
}
