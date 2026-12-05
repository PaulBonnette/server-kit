<?php

namespace PaulBonnette\ServerKit\Health;

use Illuminate\Contracts\Container\Container;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs checks on many servers at once: one SSH session per server, all in parallel.
 */
final class HealthRunner
{
    public function __construct(
        private readonly Ssh $ssh,
        private readonly Container $container,
    ) {}

    /**
     * @param  array<string, Server>  $servers
     * @param  list<string>  $categories  only checks in these categories (empty = all)
     * @param  list<string>  $only  only checks with these names (empty = all)
     * @return array<string, ServerReport>
     */
    public function run(array $servers, array $categories = [], array $only = []): array
    {
        $jobs = [];

        foreach ($servers as $name => $server) {
            $checks = $this->checksFor($server, $categories, $only);

            $commands = [];
            foreach ($checks as $check) {
                $command = $check->command($server);
                if ($command !== null) {
                    $commands[$check->name()] = $command;
                }
            }

            $process = null;
            if ($commands !== []) {
                $process = $this->ssh->script($server, RemoteScript::build($commands), (int) $server->setting('ssh.timeout', 90));
                $process->start();
            }

            $jobs[$name] = ['server' => $server, 'checks' => $checks, 'process' => $process, 'started' => microtime(true)];
        }

        $reports = [];
        foreach ($jobs as $name => $job) {
            $reports[$name] = $this->finish($job['server'], $job['checks'], $job['process'], $job['started']);
        }

        return $reports;
    }

    /** @return list<Check> */
    public function checksFor(Server $server, array $categories = [], array $only = []): array
    {
        $classes = (array) $server->setting('health_checks', $server->setting("roles.{$server->role}", []));

        $checks = [];
        foreach ($classes as $class) {
            /** @var Check $check */
            $check = $this->container->make($class);
            if ($categories !== [] && ! in_array($check->category(), $categories, true)) {
                continue;
            }
            if ($only !== [] && ! in_array($check->name(), $only, true)) {
                continue;
            }
            if (! $check->applies($server)) {
                continue;
            }
            $checks[] = $check;
        }

        return $checks;
    }

    /** @param  list<Check>  $checks */
    private function finish(Server $server, array $checks, ?Process $process, float $started): ServerReport
    {
        $outputs = [];

        if ($process !== null) {
            try {
                $process->wait();
            } catch (Throwable $e) {
                return new ServerReport($server, false, 'Timed out: '.$e->getMessage(), seconds: microtime(true) - $started);
            }

            // 255 = ssh itself failed (unreachable, refused, bad key, host key changed).
            if ($process->getExitCode() === 255) {
                $error = trim($process->getErrorOutput()) ?: 'ssh exited with 255';

                return new ServerReport($server, false, self::firstLine($error), seconds: microtime(true) - $started);
            }

            $outputs = RemoteScript::parse($process->getOutput())['outputs'];
        }

        $results = [];
        $categories = [];
        foreach ($checks as $check) {
            $name = $check->name();
            $categories[$name] = $check->category();
            $isRemote = $check->command($server) !== null;

            try {
                $results[$name] = $isRemote && ! isset($outputs[$name])
                    ? Result::skip('no output from server')
                    : $check->evaluate($server, $outputs[$name] ?? null);
            } catch (Throwable $e) {
                $results[$name] = Result::fail('check crashed: '.$e->getMessage());
            }
        }

        return new ServerReport($server, true, null, $results, $categories, microtime(true) - $started);
    }

    private static function firstLine(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text))));

        // Skip ssh's "Warning: Permanently added ..." noise.
        foreach ($lines as $line) {
            if (! str_starts_with($line, 'Warning: Permanently added')) {
                return $line;
            }
        }

        return $lines[0] ?? '';
    }
}
