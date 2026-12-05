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
}
