<?php

namespace PaulBonnette\ServerKit\Health;

use Illuminate\Contracts\Container\Container;
use PaulBonnette\ServerKit\Console\Folder;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Ssh\SshError;
use Throwable;

/**
 * Runs checks on many servers at once: one SSH session per server, many at a time,
 * while the checks that run from this machine (http, certificate, dns, exposed,
 * sitemap) run at the same time in worker processes, each check by itself. On the
 * server a few checks run at the same time too (RemoteScript::AT_ONCE). So hundreds
 * of servers take about as long as the slowest few. No result is kept for a next run.
 */
final class HealthRunner
{
    /** SSH sessions open at the same time. */
    public const SSH_AT_ONCE = 64;

    /** Worker processes for the checks that run from this machine. */
    public const LOCAL_AT_ONCE = 16;

    public function __construct(
        private readonly Ssh $ssh,
        private readonly Container $container,
    ) {}

    /**
     * @param  array<string, Server>  $servers
     * @param  list<string>  $categories  only checks in these categories (empty = all)
     * @param  list<string>  $only  only checks with these names (empty = all)
     * @param  list<string>  $groups  only checks health shows under these (Check::GROUPS; empty = all)
     * @return array<string, ServerReport>
     */
    public function run(array $servers, array $categories = [], array $only = [], array $groups = []): array
    {
        $jobs = [];
        foreach ($servers as $name => $server) {
            $checks = $this->checksFor($server, $categories, $only, $groups);
            $commands = [];
            $local = [];
            foreach ($checks as $check) {
                $command = $check->command($server);
                if ($command === null) {
                    $local[] = $check;
                } else {
                    $commands[$check->name()] = $command;
                }
            }
            $jobs[$name] = [
                'server' => $server, 'checks' => $checks, 'everything' => $categories === [] && $only === [] && $groups === [], 'commands' => $commands, 'local' => $local,
                'slow' => array_values(array_map(fn (Check $check) => $check->name(), array_filter($checks, fn (Check $check) => $check->slow()))),
                'process' => null, 'error' => null, 'started' => microtime(true), 'seconds' => null, 'outputs' => [], 'results' => [],
            ];
        }

        // A worker process for each check that asks around from here. Not for the only one: nothing would run next to it.
        $localQueue = [];   // [name, Check]
        $around = 0;
        foreach ($jobs as $name => $job) {
            foreach ($job['local'] as $check) {
                $localQueue[] = [$name, $check];
            }
            $around += count($job['local']) + count(array_filter($job['checks'], fn (Check $check) => $check->asksAround()));
        }
        $fork = $around > 1 && function_exists('pcntl_fork') && function_exists('posix_kill');
        $fork || $localQueue = [];

        $sshQueue = array_keys(array_filter($jobs, fn ($j) => $j['commands'] !== []));
        $running = [];   // name => Process
        $workers = [];   // pid => [name, Check, file]

        while ($sshQueue !== [] || $localQueue !== [] || $running !== [] || $workers !== []) {
            while ($sshQueue !== [] && count($running) < self::SSH_AT_ONCE) {
                $name = array_shift($sshQueue);
                $server = $jobs[$name]['server'];
                $process = $this->ssh->script($server, RemoteScript::build($jobs[$name]['commands'], $jobs[$name]['slow']), (int) $server->setting('ssh.timeout', 90));
                $jobs[$name]['started'] = microtime(true);
                $process->start();
                $jobs[$name]['process'] = $running[$name] = $process;
            }
            while ($localQueue !== [] && count($workers) < self::LOCAL_AT_ONCE) {
                [$name, $check] = array_shift($localQueue);
                $output = $jobs[$name]['outputs'][$check->name()] ?? null;
                [$pid, $file] = $this->fork($jobs[$name]['server'], $check, $output);
                if ($pid === null) {
                    $jobs[$name]['results'][$check->name()] = self::evaluate($jobs[$name]['server'], $check, $output);
                } else {
                    $workers[$pid] = [$name, $check, $file];
                }
            }

            $progress = false;
            foreach ($running as $name => $process) {
                try {
                    $process->checkTimeout();
                } catch (Throwable $e) {
                    $jobs[$name]['error'] = 'Timed out: '.$e->getMessage();
                }
                if ($jobs[$name]['error'] !== null || ! $process->isRunning()) {
                    $jobs[$name]['seconds'] = microtime(true) - $jobs[$name]['started'];
                    unset($running[$name]);
                    $progress = true;
                    if ($jobs[$name]['error'] !== null || $process->getExitCode() === 255) {
                        continue;
                    }
                    $jobs[$name]['outputs'] = RemoteScript::parse($process->getOutput())['outputs'];
                    foreach ($fork ? $jobs[$name]['checks'] : [] as $check) {
                        if ($check->asksAround() && isset($jobs[$name]['outputs'][$check->name()])) {
                            $localQueue[] = [$name, $check];
                        }
                    }
                }
            }
            foreach ($workers as $pid => [$name, $check, $file]) {
                if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                    $jobs[$name]['results'][$check->name()] = self::readResult($file);
                    unset($workers[$pid]);
                    $progress = true;
                }
            }
            if (! $progress && ($running !== [] || $workers !== [])) {
                usleep(10_000);
            }
        }

        $reports = [];
        foreach ($jobs as $name => $job) {
            $reports[$name] = $this->finish($job);
        }

        return $reports;
    }

    /**
     * Evaluate one check in a child process; its result comes back in a temp file.
     *
     * @return array{0: ?int, 1: string} pid (null when forking failed) and file
     */
    private function fork(Server $server, Check $check, ?Output $output): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'server-kit-health-');
        $pid = pcntl_fork();
        if ($pid === -1) {
            @unlink($file);

            return [null, $file];
        }
        if ($pid === 0) {
            file_put_contents($file, serialize(self::evaluate($server, $check, $output)));
            // Leave without running destructors or shutdown handlers: the parent's SSH
            // processes are objects here too, and destroying them would stop them.
            posix_kill(posix_getpid(), SIGKILL);
        }

        return [$pid, $file];
    }

    private static function readResult(string $file): Result
    {
        $result = @unserialize((string) @file_get_contents($file), ['allowed_classes' => [Result::class, Status::class]]);
        @unlink($file);

        return $result instanceof Result ? $result : Result::fail('check crashed: its worker process stopped without an answer');
    }

    private static function evaluate(Server $server, Check $check, ?Output $output): Result
    {
        try {
            return $check->evaluate($server, $output);
        } catch (Throwable $e) {
            return Result::fail('check crashed: '.$e->getMessage());
        }
    }

    /** Names health uses for rows of its own. */
    public const OWN_ROWS = ['at', 'duration', 'alias', 'type', 'names'];

    /**
     * Every check has a name of its own (lowercase letters, digits, dashes): --check and excuses go by it, and of two
     * with one name only one result would be seen. Those that break this don't run, and health fails until it is put right.
     *
     * @return array{0: list<Check>, 1: list<string>, 2: list<string>} the good ones; what is wrong; the wrong classes
     */
    private function named(Server $server): array
    {
        $checks = $problems = $classes = [];
        foreach ((array) $server->setting('health_checks', []) as $class) {
            /** @var Check $check */
            $check = class_exists((string) $class) ? $this->container->make($class) : new Checks\Missing((string) $class);
            $name = $check->name();
            $problem = match (true) {
                $name === '' => 'has no name',
                preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $name) !== 1 => 'has a name that is not lowercase letters, digits and dashes: '.preg_replace('/[^\x20-\x7e]/', '?', $name),
                preg_match('/(^|-)('.strtolower(implode('|', Excuse::PARTS)).')$/D', $name) === 1 => "has a name that ends like a line of an excuse in .env (-as, -since, -until): {$name}",
                in_array($name, self::OWN_ROWS, true) => "has a name health uses itself: {$name}",
                isset($checks[$name]) => "has the same name as another check: {$name}",
                default => null,
            };
            if ($problem === null) {
                $checks[$name] = $check;
            } else {
                $problems[] = "{$class} {$problem}";
                $classes[] = (string) $class;
            }
        }

        return [array_values($checks), $problems, $classes];
    }

    /** @return list<Check> */
    public function checksFor(Server $server, array $categories = [], array $only = [], array $groups = []): array
    {
        $checks = [];
        foreach ($this->named($server)[0] as $check) {
            if ($categories !== [] && ! in_array($check->category(), $categories, true)) {
                continue;
            }
            if ($groups !== [] && ! in_array($check->group(), $groups, true)) {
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

        // By group (Check::GROUPS, from the machine up to the website), and by name within each: a name is quick to find.
        $order = array_flip(Check::GROUPS);
        usort($checks, fn ($a, $b) => [$order[$a->group()] ?? 99, $a->name()] <=> [$order[$b->group()] ?? 99, $b->name()]);

        return $checks;
    }

    private function finish(array $job): ServerReport
    {
        $server = $job['server'];
        $process = $job['process'];
        $seconds = $job['seconds'] ?? microtime(true) - $job['started'];

        if ($process !== null) {
            if ($job['error'] !== null) {
                $process->stop(0);

                return new ServerReport($server, false, $job['error'], seconds: $seconds);
            }
            // 255 = ssh itself failed (unreachable, refused, bad key, host key changed).
            if ($process->getExitCode() === 255) {
                return new ServerReport($server, false, SshError::explain($server, $process->getErrorOutput()), seconds: $seconds, ssh: SshError::read($server, $process->getErrorOutput()));
            }
        }

        $excuses = (array) $server->setting('excuses', []);
        $local = array_map(fn (Check $check) => $check->name(), $job['local']);

        $results = [];
        $categories = [];
        $groups = [];
        foreach ($job['checks'] as $check) {
            $name = $check->name();
            $categories[$name] = $check->category();
            $groups[$name] = $check->group();
            $output = $job['outputs'][$name] ?? null;
            $results[$name] = $job['results'][$name] ?? ($output !== null || in_array($name, $local, true)
                ? self::evaluate($server, $check, $output)
                : Result::skip('no output from server'));
        }

        foreach ($job['checks'] as $check) {
            $result = $results[$check->name()];
            if ($result->hint === null && in_array($result->status, [Status::Warn, Status::Fail], true)) {
                $results[$check->name()] = $result = $result->withHint($check->advice($server));
            }
            if ($result->hint !== null) {
                $results[$check->name()] = $result->withHint(Folder::inAdvice($result->hint, $server));
            }
        }

        foreach ($excuses as $name => $env) {
            if (isset($results[$name])) {
                $results[$name] = $results[$name]->withExcuse(Excuse::from($env, (string) $name));
            }
        }
        [, $problems, $classes] = $this->named($server);
        if ($problems !== []) {   // after the excuses: this one can't have any
            $results['names'] = Result::fail(implode('; ', $problems).'. Not run until it has a name of its own')
                ->withHint('In '.implode(', ', $classes).', let name() return a name no other check has, in lowercase letters, digits and dashes (queue-depth).');
            [$categories['names'], $groups['names']] = ['system', 'check'];
        }
        // The rows added here among their own group.
        $order = array_flip(['check', ...Check::GROUPS]);
        uksort($results, fn ($a, $b) => ($order[$groups[$a] ?? ''] ?? 99) <=> ($order[$groups[$b] ?? ''] ?? 99));

        return new ServerReport($server, true, null, $results, $categories, $seconds, $groups);
    }
}
