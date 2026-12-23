<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\UserSetup;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Ssh\SshError;

/** Run setup scripts on a server and show their `step=` lines as they arrive. */
trait RemoteSteps
{
    /** Run a script; print its step lines. Returns stdout, or null on failure (after printing why). */
    protected function remote(Ssh $ssh, Server $server, string $script, bool $quiet = false, int $timeout = 120): ?string
    {
        $process = $ssh->script($server, $script, $timeout);
        $buffer = '';
        $process->run(function (string $type, string $chunk) use (&$buffer, $quiet) {
            if ($type !== 'out' || $quiet) {
                return;
            }
            $buffer .= $chunk;
            while (($nl = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $nl);
                $buffer = substr($buffer, $nl + 1);
                if (str_starts_with($line, 'step=')) {
                    $this->line('  <fg=green>✓</> '.substr($line, 5));
                }
            }
        });

        $out = $process->getOutput();
        $messages = UserSetup::messages($out);

        if ($process->getExitCode() !== 0 || $messages['errors'] !== []) {
            if ($quiet) {
                return null;
            }
            $why = $messages['errors'][0] ?? ($process->getExitCode() === 255
                ? SshError::explain($server, $process->getErrorOutput())   // ssh itself failed
                : (self::lastLines($process->getErrorOutput()) ?: 'exit code '.$process->getExitCode()));
            $this->components->error("{$server->destination()}: ".str_replace('\\n', "\n", $why));   // a script can say \n for a new line

            return null;
        }

        return $out;
    }

    /** Reboot, then wait until SSH answers again. */
    protected function rebootAndWait(Server $server, Ssh $ssh): bool
    {
        $reboot = $ssh->script($server, 'sudo -n systemctl reboot', 30);
        $reboot->run();   // the connection drops as the server goes down
        $this->line('  … rebooting, waiting for SSH to come back');
        sleep(10);
        $deadline = time() + 300;
        while (time() < $deadline) {
            $probe = $ssh->script($server, 'systemctl is-system-running --wait >/dev/null 2>&1; echo up', 150);
            $probe->run();
            if (str_contains($probe->getOutput(), 'up')) {
                $this->line('  <fg=green>✓</> rebooted, and back');

                return true;
            }
            sleep(5);
        }
        $this->components->error("{$server->name} didn't come back within 5 minutes of the reboot. Try: composer server health --server={$server->name}");

        return false;
    }

    /** @return array<string, string> key=value lines */
    protected static function pairs(string $out): array
    {
        $pairs = [];
        foreach (preg_split('/\R/', $out) as $line) {
            if (preg_match('/^(\w+)=(.*)$/', trim($line), $m)) {
                $pairs[$m[1]] = $m[2];
            }
        }

        return $pairs;
    }

    private static function lastLines(string $text, int $count = 3): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text)), fn ($l) => $l !== ''
            && ! str_starts_with($l, 'Warning: Permanently added')));

        return implode(' | ', array_slice($lines, -$count));
    }

    /**
     * The login can't use sudo without a password, which server-kit needs (it runs `sudo -n`). Explain, and
     * ask for the password once and add a rule. Null: nothing to ask (no terminal, or root); true: sudo works now; false: asked, and it failed.
     */
    protected function offerPasswordlessSudo(Ssh $ssh, Server $server, string $user): ?bool
    {
        if (! $this->input->isInteractive() || $user === 'root') {
            return null;
        }

        $code = $ssh->interactive($server, 'sudo -p '.escapeshellarg("{$user}'s password: ").' bash -c '.escapeshellarg(UserSetup::bootstrapSudo($user)));
        $works = $code === 0 && $this->remote($ssh, $server, 'sudo -n true', quiet: true) !== null;
        $works || $this->components->error("{$user}'s sudo password didn't work. A new Pi finishes setting itself up on its first login: log in on the Pi itself once, then run: composer server setup --server={$server->name}");

        return $works;
    }
}
