<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;

/**
 * A server that refuses this computer's key (a Raspberry Pi set up with Imager on Windows has the
 * Windows key, not WSL's): add the key through a login that does work. Used by setup.
 */
trait InstallsKey
{
    /**
     * Null: the login works, or fails for another reason (the caller reports that). True: the key was
     * added and the login works now. False: the key is refused and could not be added (explained).
     */
    protected function installKeyIfRefused(Ssh $ssh, Server $server): ?bool
    {
        $fresh = $ssh->withOptions(['ControlMaster' => 'no', 'ControlPath' => 'none', 'IdentitiesOnly' => 'no']);
        $probe = $fresh->script($server, Access::whoami(), 30);
        $probe->run();
        $methods = Access::methodsLeft($probe->getErrorOutput());
        // A changed host key (a rebuilt server) refuses the login too: your key isn't what's missing.
        $changed = str_contains($probe->getErrorOutput(), 'REMOTE HOST IDENTIFICATION HAS CHANGED');
        if ($probe->isSuccessful() || $methods === [] || $changed) {
            return null;
        }
        $takesPassword = array_intersect($methods, ['password', 'keyboard-interactive']) !== [];

        $file = Access::defaultPublicKeyFile($server->identity);
        if ($file === null) {
            $this->components->error('No SSH key on this computer. Make one: ssh-keygen -t ed25519');

            return false;
        }
        $this->line("{$server->destination()} doesn't have this computer's SSH key yet: adding it.");

        $script = Access::addKey(Access::readPublicKey($file));
        $done = false;

        // WSL: Windows has its own ssh and keys; Imager on Windows put that key on the Pi.
        if (Access::onWsl() && $this->windowsSshExists()) {
            $windows = new Ssh(['BatchMode' => 'yes', 'ConnectTimeout' => '15', 'StrictHostKeyChecking' => 'accept-new'], 'ssh.exe');
            $done = $this->remote($windows, $server->withIdentity(null), $script, quiet: true) !== null;
        }

        // The server takes a password: ssh asks for it.
        if (! $done && $takesPassword) {
            $done = $ssh->withOptions(['PubkeyAuthentication' => 'no'])
                ->interactive($server, 'bash -c '.escapeshellarg($script)) === 0;
        }

        if (! $done) {
            $this->components->error('No way in from here. Add this line to ~/.ssh/authorized_keys of '.($server->user ?? 'the login user').' on the server (its console, or keyboard and screen on a Pi), then run setup again:');
            $this->line(trim((string) file_get_contents(Access::expandHome($file))));

            return false;
        }

        $check = $fresh->script($server, Access::whoami(), 30);
        $check->run();

        return $check->isSuccessful();
    }

    private function windowsSshExists(): bool
    {
        $which = new Process(['sh', '-c', 'command -v ssh.exe']);
        $which->run();

        return $which->isSuccessful();
    }
}
