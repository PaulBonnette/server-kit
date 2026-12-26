<?php

namespace PaulBonnette\ServerKit\Deploy;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The checks before a push or a deploy, run on this computer in a clean checkout of exactly the commit
 * in question, so a fix that isn't committed can't let broken code through: the Standards, then the
 * tests or the project's own commands. One failure and nothing goes.
 *
 * What runs: the project's own list in composer.json (extra.server-kit.before_deploy) when it has one,
 * else app.before_deploy. 'ci' there means: don't run anything here, the commit must have passed CI.
 */
final class PreDeployChecks
{
    public function __construct(private readonly string $project, private readonly ?CheckTimings $timings = null) {}

    private function timings(): CheckTimings
    {
        return $this->timings ?? new CheckTimings();
    }

    /** @var (callable(string, string, int, string, ?int): void)|null event ('start', 'tick', 'done' or 'failed'), the command, seconds so far, the last line it printed, how long it usually takes */
    private $progress = null;

    private bool $skipTests = false;

    /** Deploy without running the tests (or the project's own list of checks): PHPStan and Pint still run. */
    public function skipTests(bool $skip = true): self
    {
        $this->skipTests = $skip;

        return $this;
    }

    private bool $skipCi = false;

    /** Deploy without waiting for CI (before_deploy 'ci'): the standards still run, the tests are not shown to have passed. */
    public function skipCi(bool $skip = true): self
    {
        $this->skipCi = $skip;

        return $this;
    }

    /**
     * Told while a command runs (every second: 'tick', with the last line it printed) and when it finishes ('done').
     * A long step then shows that it is working, instead of a silent minute.
     *
     * @param  callable(string, string, int, string, ?int): void  $progress
     */
    public function onProgress(callable $progress): self
    {
        $this->progress = $progress;

        return $this;
    }

    /** Seconds one command may take. */
    private const TIMEOUT = 3600;

    /** What a fresh terminal has, plus what Docker needs to find its engine. */
    private const KEEP = ['PATH', 'HOME', 'USER', 'LOGNAME', 'SHELL', 'LANG', 'LC_ALL', 'TERM', 'TMPDIR', 'SSH_AUTH_SOCK', 'COMPOSER_HOME', 'NVM_DIR', 'XDG_CONFIG_HOME', 'XDG_CACHE_HOME', 'XDG_RUNTIME_DIR', 'DOCKER_HOST', 'DOCKER_CONFIG', 'DOCKER_CONTEXT'];

    /**
     * What the project itself says to run, from composer.json in what is being deployed: false when it
     * says nothing, else its setting (null = nothing to run).
     */
    public static function declared(string $dir): mixed
    {
        if (! is_file($file = "{$dir}/composer.json")) {
            return false;
        }
        $json = json_decode((string) file_get_contents($file), true);
        if (! is_array($json)) {
            throw new RuntimeException('composer.json in what is being deployed is not valid JSON. Check it with: composer validate');
        }
        $mine = $json['extra']['server-kit'] ?? null;

        return is_array($mine) && array_key_exists('before_deploy', $mine) ? $mine['before_deploy'] : false;
    }

    /** The names CI must have run when $setting asks for CI ('ci', or {"ci": ["tests", "phpstan"]}), else null. */
    public static function ciRequired(mixed $setting): ?array
    {
        if ($setting === 'ci') {
            return [];
        }

        return is_array($setting) && array_key_exists('ci', $setting) ? array_values(array_map('strval', (array) $setting['ci'])) : null;
    }

    /**
     * The commands to run for the project in $dir. 'auto' (the standard): the tests when it has a
     * phpunit.xml, PHPStan when it has a phpstan.neon. A list: exactly those. null: none.
     *
     * @return list<string>
     */
    public static function commands(string|array|null $setting, string $dir): array
    {
        if ($setting === null || $setting === false) {
            return [];
        }
        if ($setting !== 'auto') {
            return array_values(array_filter(array_map(fn ($c) => trim((string) $c), (array) $setting)));
        }
        $has = fn (array $files) => array_filter($files, fn (string $file) => is_file("{$dir}/{$file}")) !== [];
        $commands = [];
        if ($has(['phpunit.xml', 'phpunit.xml.dist'])) {
            $commands[] = 'php artisan test';
        }
        if ($has(['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'])) {
            $commands[] = 'vendor/bin/phpstan analyse --no-progress --memory-limit=1G';
        }

        return $commands;
    }

    /**
     * Check out the code and check it: the standards (Pint, PHPStan) first, then the tests or the
     * project's own commands, or CI. Returns null when all passed, else what failed and the end of
     * what it printed.
     *
     * @param  array{commit?: string, repository?: string, branch?: string, folder?: string}  $source  what the server gets
     * @param  array{install?: string, build?: string}|null  $assets  app.assets: tests that render pages need the built files
     * @param  callable(string): void  $step  a step that starts with '!' is a warning
     * @param  (callable(string): void)|null  $live  gets the commands' output as it comes
     * @param  GitRemote|null  $repo  where CI results are asked for
     * @param  Standards|null  $standards  null = none required
     * @param  string|null  $home  the project's folder on this computer, where a missing package or phpstan.neon is added
     * @param  bool  $runTests  false = standards only (a push to a branch that isn't deployed, or one CI tests later)
     * @return array{command: string, output: string}|null
     */
    public function run(array $source, string|array|null $setting, ?array $assets, callable $step, ?callable $live = null, ?GitRemote $repo = null, ?Standards $standards = null, ?string $home = null, bool $runTests = true): ?array
    {
        $standards ??= Standards::off();
        $dir = sys_get_temp_dir().'/server-kit-checks-'.getmypid();
        $containers = 'server-kit-checks-'.getmypid();
        $this->must(['rm', '-rf', $dir], sys_get_temp_dir());
        $worktree = isset($source['commit']) && ! isset($source['repository']);
        $compose = false;

        try {
            $step(isset($source['repository']) ? 'cloning '.$source['repository'] : 'making a clean copy of the code');
            $this->checkout($source, $dir, $worktree);
            $declared = self::declared($dir);
            if ($declared !== false) {
                $setting = $declared;
                $step('this project lists its own checks in composer.json');
            }
            $laravel = is_file("{$dir}/artisan");
            $testsRequired = $laravel && $standards->tests;
            $ownList = $declared !== false;
            if ($testsRequired && ($setting === null || $setting === false)) {
                [$setting, $ownList] = ['auto', false];   // "no checks" doesn't switch the required tests off
                $step('!before_deploy is null, but tests are required (app.tests): running them');
            }

            $required = self::ciRequired($setting);
            $commands = $required === null ? self::commands($setting, $dir) : [];
            if ($required !== null && $this->skipCi) {
                $step("!CI skipped (--skip-ci): nothing shows that this commit's tests passed");
                $required = null;
            }
            if ($setting === 'auto') {
                $commands = array_values(array_filter($commands, fn (string $c) => ! ($standards->phpstan && $laravel && $c === Standards::PHPSTAN)
                    && ! (! $standards->tests && $c === 'php artisan test')));
                if ($testsRequired && $runTests && ! in_array('php artisan test', $commands, true)) {
                    $step('!this project has no tests (no phpunit.xml): nothing shows that it works');
                }
            }
            if (! $runTests) {
                [$commands, $required] = [[], null];
            }
            if ($this->skipTests && ($commands !== [] || $required !== null)) {
                $step($ownList
                    ? '!the checks this project lists in composer.json were skipped (--skip-tests): they are its tests. PHPStan and Pint still run'
                    : '!tests skipped (--skip-tests): nothing here shows they pass. PHPStan and Pint still run');
                [$commands, $required] = [[], null];
            }
            $phpstan = $laravel && $standards->phpstan;
            $pint = $laravel && $standards->pint;

            if ($commands === [] && $required === null && ! $phpstan && ! $pint) {
                $step($declared !== false ? 'nothing to run: composer.json switches the checks off' : 'nothing to run: no phpunit.xml and no phpstan.neon in what is being deployed');

                return null;
            }

            $env = self::cleanEnvironment();
            foreach (['compose.yaml', 'compose.yml', 'docker-compose.yml', 'docker-compose.yaml'] as $file) {
                if (is_file("{$dir}/{$file}")) {
                    // Containers of the checks get their own name, so they never touch the ones you develop with.
                    $compose = true;
                    $env = ['COMPOSE_PROJECT_NAME' => $containers, 'WWWUSER' => (string) getmyuid(), 'WWWGROUP' => (string) getmygid()] + $env;
                }
            }
            $env = ['SERVER_KIT_COMMIT' => $source['commit'] ?? ''] + $env;

            // 'auto' and config lists get the project set up here. A project's own list does its own
            // setting up (in containers, say), so for the standards alone a lighter setup is done:
            // they only read the code, and this computer may lack the project's PHP extensions.
            $full = ! $ownList && $commands !== [];
            $setup = match (true) {
                $full => $this->setup($dir, $assets),
                $phpstan || $pint => $this->setup($dir, null, ' --ignore-platform-reqs'),
                default => [],
            };
            $planned = [...$setup, ...($pint ? [Standards::PINT] : []), ...($phpstan ? [Standards::PHPSTAN] : []), ...$commands];
            if ($planned !== []) {
                $known = array_filter(array_map(fn (string $c) => $this->timings()->estimate($this->project, $c), $planned), fn ($t) => $t !== null);
                $step($known === []
                    ? 'first time checking this project here, so no time to expect yet: this run is timed, and the next one says how long it takes'
                    : 'these checks usually take '.CheckTimings::say((int) array_sum($known)).' here'.(count($known) < count($planned) ? ' (some steps are new)' : ''));
            }
            foreach ($setup as $command) {
                if (($failure = $this->step($command, $dir, $env, $step, $live)) !== null) {
                    return $failure;
                }
            }

            if ($pint) {
                $this->need('laravel/pint', 'vendor/bin/pint', $dir, $home, $full, $env, $step);
                if (($failure = $this->step(Standards::PINT, $dir, $env, $step, $live)) !== null) {
                    return $failure;
                }
            }
            if ($phpstan) {
                if (Standards::configFile($dir) === null) {
                    $this->need('larastan/larastan', 'vendor/larastan/larastan', $dir, $home, $full, $env, $step);
                    $this->writeConfig($dir, $home, $step);
                } else {
                    $this->need('larastan/larastan', 'vendor/bin/phpstan', $dir, $home, $full, $env, $step);
                    if (($problem = Standards::levelProblem($dir)) !== null) {
                        return ['command' => 'PHPStan level', 'output' => $problem];
                    }
                }
                if (($failure = $this->step(Standards::PHPSTAN, $dir, $env, $step, $live)) !== null) {
                    return $failure;
                }
            }

            foreach ($commands as $command) {
                if (($failure = $this->step($command, $dir, $env, $step, $live)) !== null) {
                    return $failure;
                }
            }

            return $required === null ? null : $this->ci($source, $repo, $required, $step);
        } finally {
            if ($compose) {
                // Whatever happened, nothing the checks started stays up.
                (new Process(['docker', 'compose', '-p', $containers, 'down', '--volumes', '--remove-orphans'], sys_get_temp_dir(), null, null, 300))->run();
            }
            if ($worktree) {
                (new Process(['git', 'worktree', 'remove', '--force', $dir], $this->project))->run();
            }
            (new Process(['rm', '-rf', $dir]))->run();
        }
    }

    /** @return array{command: string, output: string}|null */
    private function step(string $command, string $dir, array $env, callable $step, ?callable $live): ?array
    {
        $usually = $this->timings()->estimate($this->project, $command);
        // A step is one line: it starts as "… command", and "✓ command (3s)" takes its place when it ends.
        $this->progress !== null
            ? ($this->progress)('start', $command, 0, '', $usually)
            : $step($command.($usually !== null ? ' (usually '.CheckTimings::say($usually).')' : ''));
        $began = microtime(true);
        $output = $this->failed($command, $dir, $env, $live, $command, $usually);
        $took = (int) round(microtime(true) - $began);
        if ($output === null) {
            $this->timings()->record($this->project, $command, $took);   // only a pass counts: a failure stops early
        }
        $this->progress !== null && ($this->progress)($output === null ? 'done' : 'failed', $command, $took, '', $usually);

        if ($output !== null && str_starts_with($command, 'composer install') && preg_match_all("/PHP's ([a-z0-9_]+) extension/", $output, $m) && $m[1] !== []) {
            $names = array_values(array_unique($m[1]));
            $output .= "\n\nThis computer's PHP lacks: ".implode(', ', $names).'. The checks run the project here, so install '.(count($names) === 1 ? 'it' : 'them').' (Ubuntu: sudo apt install '.implode(' ', array_map(fn ($n) => "php-{$n}", $names)).') and run this again.';
        }

        return $output === null ? null : ['command' => $command, 'output' => $output];
    }

    /**
     * A tool a standard needs: put into the clean copy when the code doesn't bring it, and added to the
     * project on this computer (never to a server) so it is there next time.
     */
    private function need(string $package, string $path, string $dir, ?string $home, bool $full, array $env, callable $step): void
    {
        if (file_exists("{$dir}/{$path}")) {
            return;
        }
        $require = "composer require --dev {$package} --no-interaction --no-progress";
        $step("{$package} isn't in this code: adding it to the clean copy");
        if (($output = $this->failed($require.($full ? '' : ' --ignore-platform-reqs'), $dir, $env)) !== null) {
            throw new RuntimeException("{$package} couldn't be installed:\n{$output}");
        }
        if ($home === null || ! is_file($file = "{$home}/composer.json")) {
            $step("!{$package} is missing from that project: add it there with: composer require --dev {$package}");

            return;
        }
        $json = (array) json_decode((string) file_get_contents($file), true);
        if (isset($json['require'][$package]) || isset($json['require-dev'][$package])) {
            $step("!{$package} is in your composer.json but not in what is being checked: commit composer.json and composer.lock");

            return;
        }
        $clean = self::cleanEnvironment();
        if ($this->failed($require, $home, $clean) !== null && $this->failed("{$require} --ignore-platform-reqs", $home, $clean) !== null) {
            $step("!couldn't add {$package} to your project: run composer require --dev {$package} there");

            return;
        }
        $step("!added {$package} to your project on this computer (not to any server): commit composer.json and composer.lock");
    }

    private function writeConfig(string $dir, ?string $home, callable $step): void
    {
        $config = Standards::starterConfig($dir);
        file_put_contents("{$dir}/phpstan.neon", $config);
        if ($home !== null && is_dir($home) && Standards::configFile($home) === null && @file_put_contents("{$home}/phpstan.neon", $config) !== false) {
            $step('!this project had no phpstan.neon: wrote one (level '.Standards::LEVEL.') into your project. Commit it');
        } elseif ($home !== null && Standards::configFile($home) !== null) {
            $step('!your phpstan.neon isn\'t in what is being checked (commit it): using server-kit\'s default this time');
        } else {
            $step('!this project has no phpstan.neon: checked with server-kit\'s default (level '.Standards::LEVEL.')');
        }
    }

    /** @return array{command: string, output: string}|null */
    private function ci(array $source, ?GitRemote $repo, array $required, callable $step): ?array
    {
        if (! isset($source['commit']) || $repo === null) {
            throw new RuntimeException("'ci' needs a git source: a folder has no commit for CI to have tested. Set SERVER_KIT_n_SOURCE to the repository, or list commands instead of 'ci'.");
        }
        $short = substr($source['commit'], 0, 7);
        $step("asking {$repo->host} whether CI passed for {$short}");
        $results = CiStatus::results($repo, $source['commit']);
        foreach ($results as $result) {
            $step("{$result['name']}: {$result['state']}");
        }
        $problem = CiStatus::problem($results, $required);

        return $problem === null ? null : [
            'command' => "CI for {$short}",
            'output' => ucfirst($problem).".\nhttps://{$repo->host}/{$repo->path}/commit/{$source['commit']}/checks",
        ];
    }

    private function checkout(array $source, string $dir, bool $worktree): void
    {
        if (isset($source['folder'])) {
            $this->must(['rsync', '-a', '--filter=:- .gitignore', '--exclude=.git/', '--exclude=node_modules/', '--exclude=/vendor/', '--exclude=/.env', rtrim($source['folder'], '/').'/', "{$dir}/"], sys_get_temp_dir());
        } elseif ($worktree) {
            $commit = $source['commit'];
            $have = new Process(['git', 'cat-file', '-e', "{$commit}^{commit}"], $this->project);
            if ($have->run() !== 0) {
                $this->must(['git', 'fetch', '--quiet', 'origin'], $this->project);
            }
            $this->must(['git', 'worktree', 'add', '--quiet', '--detach', '--force', $dir, $commit], $this->project);
        } else {
            $this->must(['git', 'clone', '--quiet', '--depth', '1', '--branch', $source['branch'], $source['repository'], $dir], sys_get_temp_dir());
            // The commit the server gets, even if the branch has moved since it was looked up.
            if (isset($source['commit'])) {
                $have = new Process(['git', 'cat-file', '-e', "{$source['commit']}^{commit}"], $dir);
                if ($have->run() !== 0) {
                    $this->must(['git', 'fetch', '--quiet', '--depth', '1', 'origin', $source['commit']], $dir);
                }
                $this->must(['git', 'checkout', '--quiet', '--detach', $source['commit']], $dir);
            }
        }
    }

    /** @return list<string> what a fresh checkout needs before its tests can run */
    private function setup(string $dir, ?array $assets, string $flags = ''): array
    {
        if (is_file("{$dir}/.env.example") && ! is_file("{$dir}/.env")) {
            copy("{$dir}/.env.example", "{$dir}/.env");
        }
        $commands = ['composer install --no-interaction --prefer-dist --no-progress'.$flags];
        if (is_file("{$dir}/.env") && is_file("{$dir}/artisan")) {
            $commands[] = 'php artisan key:generate --no-interaction';
        }
        if ($assets !== null && AssetBuild::nothingToBuild($dir) === null) {
            $commands[] = (string) ($assets['install'] ?? (is_file("{$dir}/package-lock.json") ? 'npm ci' : 'npm install'));
            $commands[] = (string) ($assets['build'] ?? 'npm run build');
        }

        return $commands;
    }

    /**
     * This command runs inside Laravel, whose .env is now in the environment: the checks must not see it
     * (its database, its keys), only what a fresh terminal would have.
     *
     * @return array<string, string|false> false removes the variable
     */
    public static function cleanEnvironment(): array
    {
        $env = [];
        foreach (array_keys(getenv() + $_ENV) as $name) {
            if (! in_array($name, self::KEEP, true)) {
                $env[$name] = false;
            }
        }
        if (($path = AssetBuild::nodePath()) !== null) {
            $env['PATH'] = $path;
        }

        return $env;
    }

    /** Null when the command succeeds, else the last lines it printed. */
    private function failed(string $command, string $dir, array $env, ?callable $live = null, ?string $announce = null, ?int $usually = null): ?string
    {
        $process = new Process(['sh', '-c', "exec 2>&1\n{$command}"], $dir, $env, null, self::TIMEOUT);
        $last = '';
        $started = microtime(true);
        try {
            $process->start(function (string $type, string $data) use ($live, &$last) {
                $live !== null && $live($data);
                // What it printed last, without colours: shows that it is getting somewhere.
                $lines = preg_split('/\R/', trim((string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $data))) ?: [];
                if (($line = trim((string) end($lines))) !== '') {
                    $last = $line;
                }
            });
            $tick = 0;
            while ($process->isRunning()) {
                $process->checkTimeout();
                usleep(200000);
                $seconds = (int) (microtime(true) - $started);
                if ($announce !== null && $this->progress !== null && $seconds > $tick) {
                    $tick = $seconds;
                    ($this->progress)('tick', $announce, $seconds, $last, $usually);
                }
            }
        } catch (ProcessTimedOutException) {
            return trim($process->getOutput())."\nStopped after ".(self::TIMEOUT / 60).' minutes.';
        }
        if ($process->isSuccessful()) {
            return null;
        }

        // Composer lists every ini file PHP reads, which can be more than these 40 lines: the reason comes before it.
        $lines = preg_grep('/^\s*- \S+\.ini\s*$/', preg_split('/\R/', rtrim($process->getOutput())) ?: [], PREG_GREP_INVERT) ?: [];

        return implode("\n", array_slice($lines, -40));
    }

    private function must(array $command, string $cwd): void
    {
        $process = new Process($command, $cwd, null, null, 600);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException(implode(' ', array_slice($command, 0, 3)).' failed: '.trim($process->getErrorOutput()));
        }
    }
}
