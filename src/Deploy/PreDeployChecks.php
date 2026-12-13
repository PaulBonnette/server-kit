<?php

namespace PaulBonnette\ServerKit\Deploy;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The project's own checks (tests, PHPStan), run on this computer before a deploy touches the server:
 * in a clean checkout of exactly the commit the server is going to get, so a fix that isn't committed
 * and pushed can't let broken code through. One failure and there is no deploy (app.before_deploy).
 */
final class PreDeployChecks
{
    public function __construct(private readonly string $project) {}

    /**
     * The commands to run for the project in $dir. 'auto' (the standard): the tests when it has a
     * phpunit.xml, PHPStan when it has a phpstan.neon. A list: exactly those. null: none.
     *
     * @return list<string>
     */
    public static function commands(string|array|null $setting, string $dir): array
    {
        if ($setting === null) {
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
     * Check out the code, install it and run the commands. Returns null when all passed, else what failed
     * and the end of what it printed.
     *
     * @param  array{commit?: string, repository?: string, branch?: string, folder?: string}  $source  what the server gets
     * @param  array{install?: string, build?: string}|null  $assets  app.assets: tests that render pages need the built files
     * @param  callable(string): void  $step
     * @return array{command: string, output: string}|null
     */
    public function run(array $source, string|array $setting, ?array $assets, callable $step): ?array
    {
        $dir = sys_get_temp_dir().'/server-kit-checks-'.getmypid();
        $this->must(['rm', '-rf', $dir], sys_get_temp_dir());
        $worktree = isset($source['commit']) && ! isset($source['repository']);

        try {
            $this->checkout($source, $dir, $worktree);
            $commands = self::commands($setting, $dir);
            if ($commands === []) {
                $step('nothing to run: no phpunit.xml and no phpstan.neon in what is being deployed');

                return null;
            }
            $env = self::cleanEnvironment();
            foreach ($this->setup($dir, $assets) as $command) {
                $step($command);
                if (($output = $this->failed($command, $dir, $env)) !== null) {
                    return ['command' => $command, 'output' => $output];
                }
            }
            foreach ($commands as $command) {
                $step($command);
                if (($output = $this->failed($command, $dir, $env)) !== null) {
                    return ['command' => $command, 'output' => $output];
                }
            }

            return null;
        } finally {
            if ($worktree) {
                (new Process(['git', 'worktree', 'remove', '--force', $dir], $this->project))->run();
            }
            (new Process(['rm', '-rf', $dir]))->run();
        }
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
        }
    }

    /** @return list<string> what a fresh checkout needs before its tests can run */
    private function setup(string $dir, ?array $assets): array
    {
        if (is_file("{$dir}/.env.example") && ! is_file("{$dir}/.env")) {
            copy("{$dir}/.env.example", "{$dir}/.env");
        }
        $commands = ['composer install --no-interaction --prefer-dist --no-progress'];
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
        $keep = ['PATH', 'HOME', 'USER', 'LOGNAME', 'SHELL', 'LANG', 'LC_ALL', 'TERM', 'TMPDIR', 'SSH_AUTH_SOCK', 'COMPOSER_HOME', 'NVM_DIR', 'XDG_CONFIG_HOME', 'XDG_CACHE_HOME'];
        $env = [];
        foreach (array_keys(getenv() + $_ENV) as $name) {
            if (! in_array($name, $keep, true)) {
                $env[$name] = false;
            }
        }
        if (($path = AssetBuild::nodePath()) !== null) {
            $env['PATH'] = $path;
        }

        return $env;
    }

    /** Null when the command succeeds, else the last lines it printed. */
    private function failed(string $command, string $dir, array $env): ?string
    {
        $process = new Process(['sh', '-c', $command.' 2>&1'], $dir, $env, null, 1800);
        $process->run();
        if ($process->isSuccessful()) {
            return null;
        }

        return implode("\n", array_slice(preg_split('/\R/', rtrim($process->getOutput())), -40));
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
