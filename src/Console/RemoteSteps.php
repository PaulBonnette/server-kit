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
            $this->components->error("{$server->destination()}: {$why}");

            return null;
        }

        return $out;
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
     * with the user's yes let them type the password once so a rule is added. True when sudo works afterwards.
     */
    protected function offerPasswordlessSudo(Ssh $ssh, Server $server, string $user): bool
    {
        if (! $this->input->isInteractive() || $user === 'root') {
            return false;
        }

        $this->components->warn("{$user} has to type a password to use sudo, and server-kit can't: it runs every command without one.");
        $this->line("  I can add a rule that lets {$user} use sudo without a password. You type {$user}'s password once, here.");
        $this->line('  It is temporary: when setup replaces the Raspberry Pi first login it removes that sudo rule again.');
        if (! $this->components->confirm("Add the sudo rule for {$user} now?", true)) {
            return false;
        }

        $code = $ssh->interactive($server, 'sudo bash -c '.escapeshellarg(UserSetup::bootstrapSudo($user)));
        $works = $code === 0 && $this->remote($ssh, $server, 'sudo -n true', quiet: true) !== null;
        $works
            ? $this->line("  <fg=green>✓</> {$user} can use sudo without a password now")
            : $this->components->error("That did not work (wrong password, or {$user} is not allowed to use sudo at all).");

        return $works;
    }
}
