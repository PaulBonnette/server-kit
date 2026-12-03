<?php

namespace PaulBonnette\ServerKit\Ssh;

use PaulBonnette\ServerKit\Servers\Server;
use Symfony\Component\Process\Process;

/**
 * Builds and runs the system `ssh` client. Uses your own keys, agent and ~/.ssh/config.
 */
final class Ssh
{
    /** @param  array<string, string>  $options  ssh -o options */
    public function __construct(
        private readonly array $options = [],
        private readonly string $binary = 'ssh',
    ) {}

    /**
     * @param  list<string>  $remote  remote command words (already shell-safe)
     * @return list<string>
     */
    public function command(Server $server, array $remote = [], bool $tty = false, bool $batch = true): array
    {
        $cmd = [$this->binary];

        foreach ($this->options as $key => $value) {
            if (! $batch && $key === 'BatchMode') {
                continue;
            }
            $cmd[] = '-o';
            $cmd[] = "{$key}={$value}";
        }

        if ($server->port !== 22) {
            $cmd[] = '-p';
            $cmd[] = (string) $server->port;
        }

        if ($server->identity) {
            $cmd[] = '-i';
            $cmd[] = self::expandHome($server->identity);
        }

        if ($tty) {
            $cmd[] = '-t';
        }

        $cmd[] = $server->destination();

        return [...$cmd, ...$remote];
    }

    /** A copy with extra or replaced ssh -o options. */
    public function withOptions(array $options): self
    {
        return new self(array_replace($this->options, $options), $this->binary);
    }

    /** A process that runs $script with bash on the server (script sent on stdin). */
    public function script(Server $server, string $script, int $timeout = 90): Process
    {
        $process = new Process($this->command($server, ['bash', '-s']));
        $process->setInput($script);
        $process->setTimeout($timeout);

        return $process;
    }

    /** Run a command attached to this terminal. Returns the exit code. */
    public function interactive(Server $server, ?string $remoteCommand = null): int
    {
        $remote = $remoteCommand === null ? [] : [$remoteCommand];
        $cmd = $this->command($server, $remote, tty: true, batch: false);

        $process = proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes);
        if (! is_resource($process)) {
            return 1;
        }

        return proc_close($process);
    }

    private static function expandHome(string $path): string
    {
        if (str_starts_with($path, '~/')) {
            $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');

            return $home.substr($path, 1);
        }

        return $path;
    }
}
