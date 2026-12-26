<?php

namespace PaulBonnette\ServerKit\Health;

use Illuminate\Contracts\Container\Container;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Ssh\SshError;
use Throwable;

/**
 * Runs checks on many servers at once: one SSH session per server, many at a time,
 * while the checks that run from this machine (http, certificate, dns, exposed,
 * sitemap) run for several servers at the same time in worker processes.
 * So hundreds of servers take about as long as the slowest few.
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
     * @return array<string, ServerReport>
     */
    public function run(array $servers, array $categories = [], array $only = []): array
    {
        $jobs = [];
        foreach ($servers as $name => $server) {
            $checks = $this->checksFor($server, $categories, $only);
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
                'server' => $server, 'checks' => $checks, 'skipped' => $this->skippedFor($server, $categories, $only), 'everything' => $categories === [] && $only === [], 'commands' => $commands, 'local' => $local,
                'process' => null, 'error' => null, 'started' => microtime(true), 'seconds' => null, 'localResults' => null,
            ];
        }

        // Fork only when it saves time: more than one server has checks that run from here.
        $withLocal = array_keys(array_filter($jobs, fn ($j) => $j['local'] !== []));
        $fork = count($withLocal) > 1 && function_exists('pcntl_fork') && function_exists('posix_kill');

        $sshQueue = array_keys(array_filter($jobs, fn ($j) => $j['commands'] !== []));
        $localQueue = $fork ? $withLocal : [];
        $running = [];   // name => Process
        $workers = [];   // pid => [name, file]

        while ($sshQueue !== [] || $localQueue !== [] || $running !== [] || $workers !== []) {
            while ($sshQueue !== [] && count($running) < self::SSH_AT_ONCE) {
                $name = array_shift($sshQueue);
                $server = $jobs[$name]['server'];
                $process = $this->ssh->script($server, RemoteScript::build($jobs[$name]['commands']), (int) $server->setting('ssh.timeout', 90));
                $jobs[$name]['started'] = microtime(true);
                $process->start();
                $jobs[$name]['process'] = $running[$name] = $process;
            }
            while ($localQueue !== [] && count($workers) < self::LOCAL_AT_ONCE) {
                $name = array_shift($localQueue);
                [$pid, $file] = $this->fork($jobs[$name]['server'], $jobs[$name]['local']);
                if ($pid === null) {
                    $jobs[$name]['localResults'] = $this->evaluateLocal($jobs[$name]['server'], $jobs[$name]['local']);
                } else {
                    $workers[$pid] = [$name, $file];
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
                }
            }
            foreach ($workers as $pid => [$name, $file]) {
                if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                    $jobs[$name]['localResults'] = self::readResults($file, $jobs[$name]['local']);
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
     * Run a server's local checks in a child process; its results come back in a temp file.
     *
     * @param  list<Check>  $checks
     * @return array{0: ?int, 1: ?string}  pid and file, or nulls when forking failed
     */
    private function fork(Server $server, array $checks): array
    {
        $file = tempnam(sys_get_temp_dir(), 'server-kit-health-');
        $pid = pcntl_fork();
        if ($pid === -1) {
            @unlink($file);

            return [null, null];
        }
        if ($pid === 0) {
            file_put_contents($file, serialize($this->evaluateLocal($server, $checks)));
            // Leave without running destructors or shutdown handlers: the parent's SSH
            // processes are objects here too, and destroying them would stop them.
            posix_kill(posix_getpid(), SIGKILL);
        }

        return [$pid, $file];
    }

    /**
     * @param  list<Check>  $checks
     * @return array<string, Result>
     */
    private static function readResults(string $file, array $checks): array
    {
        $data = @unserialize((string) @file_get_contents($file), ['allowed_classes' => [Result::class, Status::class]]);
        @unlink($file);
        if (is_array($data)) {
            return $data;
        }
        $results = [];
        foreach ($checks as $check) {
            $results[$check->name()] = Result::fail('check crashed: its worker process stopped without an answer');
        }

        return $results;
    }

    /**
     * @param  list<Check>  $checks
     * @return array<string, Result>
     */
    private function evaluateLocal(Server $server, array $checks): array
    {
        $results = [];
        foreach ($checks as $check) {
            try {
                $results[$check->name()] = $check->evaluate($server, null);
            } catch (Throwable $e) {
                $results[$check->name()] = Result::fail('check crashed: '.$e->getMessage());
            }
        }

        return $results;
    }

    /** @return list<Check> */
    public function checksFor(Server $server, array $categories = [], array $only = []): array
    {
        return $this->pick($server, $categories, $only, false);
    }

    /** The checks config/server-kit.php turns off ('checks' => ['skip' => ...]) that would run here. @return list<Check> */
    public function skippedFor(Server $server, array $categories = [], array $only = []): array
    {
        return $this->pick($server, $categories, $only, true);
    }

    /** Names health uses for rows of its own. */
    private const OWN_ROWS = ['type', 'checked', 'names', 'excuses'];

    /**
     * Every check has a name of its own (lowercase letters, digits, dashes): --check and excuses go by it, and of two
     * with one name only one result would be seen. Those that break this don't run, and health fails until it is put right.
     *
     * @return array{0: list<Check>, 1: list<string>, 2: list<string>}  the good ones; what is wrong; the wrong classes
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
    private function pick(Server $server, array $categories, array $only, bool $skipped): array
    {
        $checks = [];
        foreach ($this->named($server)[0] as $check) {
            if ($categories !== [] && ! in_array($check->category(), $categories, true)) {
                continue;
            }
            if ($only !== [] && ! in_array($check->name(), $only, true)) {
                continue;
            }
            if (in_array($check->name(), (array) $server->setting('checks.skip', []), true) !== $skipped) {
                continue;
            }
            if (! $check->applies($server)) {
                continue;
            }
            $checks[] = $check;
        }

        // By group (Check::GROUPS), keeping the list's order within each.
        $order = array_flip(Check::GROUPS);
        uksort($checks, fn ($a, $b) => [$order[$checks[$a]->group()] ?? 99, $a] <=> [$order[$checks[$b]->group()] ?? 99, $b]);

        return array_values($checks);
    }

    private function finish(array $job): ServerReport
    {
        $server = $job['server'];
        $process = $job['process'];
        $seconds = $job['seconds'] ?? microtime(true) - $job['started'];
        $outputs = [];

        if ($process !== null) {
            if ($job['error'] !== null) {
                $process->stop(0);

                return new ServerReport($server, false, $job['error'], seconds: $seconds);
            }
            // 255 = ssh itself failed (unreachable, refused, bad key, host key changed).
            if ($process->getExitCode() === 255) {
                return new ServerReport($server, false, SshError::explain($server, $process->getErrorOutput()) ?: 'ssh exited with 255', seconds: $seconds);
            }

            $outputs = RemoteScript::parse($process->getOutput())['outputs'];
        }

        $excuses = (array) $server->setting('excuses', []);
        $local = $job['localResults'] ?? $this->evaluateLocal($server, $job['local']);

        $results = [];
        $categories = [];
        $groups = [];
        foreach ($job['checks'] as $check) {
            $name = $check->name();
            $categories[$name] = $check->category();
            $groups[$name] = $check->group();
            if (array_key_exists($name, $local)) {
                $results[$name] = $local[$name];

                continue;
            }
            try {
                $results[$name] = isset($outputs[$name])
                    ? $check->evaluate($server, $outputs[$name])
                    : Result::skip('no output from server');
            } catch (Throwable $e) {
                $results[$name] = Result::fail('check crashed: '.$e->getMessage());
            }
        }

        foreach ($job['checks'] as $check) {
            $result = $results[$check->name()];
            if ($result->hint === null && in_array($result->status, [Status::Warn, Status::Fail], true)) {
                $results[$check->name()] = $result->withHint($check->advice($server));
            }
        }

        // Turned off in config/server-kit.php: said, never silent. A reason belongs with it, as with every excuse.
        foreach ($job['skipped'] as $check) {
            $name = $check->name();
            $categories[$name] = $check->category();
            $groups[$name] = $check->group();
            $results[$name] = new Result(Status::Note, "not checked: 'checks' => ['skip'] in config/server-kit.php turns it off");
            if (! isset($excuses[$name])) {
                $results[$name] = $results[$name]->withHint("Better: composer server excuse --server={$server->name} --check={$name} --as=".(in_array($name, Excuse::ONLY_WARNING, true) ? 'warning' : 'note')." --reason=\"why\"  (then take it out of 'skip': it is checked, and your reason is shown)");
            }
        }
        foreach ($excuses as $name => $text) {
            if (isset($results[$name])) {
                $results[$name] = $results[$name]->withExcuse(Excuse::parse((string) $text, check: (string) $name));
            }
        }
        // A name with a typing error would excuse nothing and never be noticed.
        [$named, $problems, $classes] = $this->named($server);
        $known = array_map(fn (Check $check) => $check->name(), $named);
        $unknown = array_diff(array_map('strval', array_keys($excuses)), $known);
        if ($job['everything'] && $unknown !== []) {
            $results['excuses'] = Result::warn('.env excuses what is no check: '.implode(', ', array_map(fn ($n) => 'SERVER_KIT_n_'.Excuse::key($n), $unknown)))
                ->withHint("Correct the name in .env, or take it out: composer server excuse --server={$server->name} --check=".reset($unknown).' --as=normal');
            [$categories['excuses'], $groups['excuses']] = ['system', 'check'];
        }
        if ($problems !== []) {   // after the excuses: this one can't have any
            $results['names'] = Result::fail(implode('; ', $problems).'. Not run until it has a name of its own')
                ->withHint('In '.implode(', ', $classes).', let name() return a name no other check has, in lowercase letters, digits and dashes (queue-depth).');
            [$categories['names'], $groups['names']] = ['system', 'check'];
        }
        // The turned-off ones among their own group.
        $order = array_flip(['check', ...Check::GROUPS]);
        uksort($results, fn ($a, $b) => ($order[$groups[$a] ?? ''] ?? 99) <=> ($order[$groups[$b] ?? ''] ?? 99));

        return new ServerReport($server, true, null, $results, $categories, $seconds, $groups);
    }
}
