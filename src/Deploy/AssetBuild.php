<?php

namespace PaulBonnette\ServerKit\Deploy;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The front-end build (Vite) for one commit, made on this computer. When your project folder is exactly that
 * commit (nothing changed), it is built right there, with your own vendor/ and node_modules/. Otherwise in a
 * clean checkout of the commit (git worktree) in a temporary folder, its packages installed, so the files match
 * the code on the server whatever is in your working copy. The built folder is then packed for upload.
 */
final class AssetBuild
{
    /** @param  array{install?: string, build?: string, folder?: string}  $settings  app.assets */
    public function __construct(
        private readonly string $project,
        private readonly array $settings,
    ) {}

    /** Why there's nothing to build, or null when there is: no package.json, or no "build" script in it. */
    public static function nothingToBuild(string $project): ?string
    {
        $file = "{$project}/package.json";
        if (! is_file($file)) {
            return 'no package.json';
        }
        $json = json_decode((string) file_get_contents($file), true);

        return isset($json['scripts']['build']) ? null : 'no "build" script in package.json';
    }

    public function folder(): string
    {
        return trim((string) ($this->settings['folder'] ?? 'public/build'), '/');
    }

    /**
     * Build $commit and pack its build folder. $env: lines for the checkout's .env
     * (the server's VITE_* values: Vite reads them at build time).
     *
     * @param  callable(string): void  $step  called with a short line for each stage
     * @return array{archive: string, files: int, bytes: int} a .tar.gz of the build folder (without 'hot')
     */
    public function build(string $commit, string $env, callable $step): array
    {
        if (! preg_match('/^[0-9a-f]{7,40}$/', $commit)) {
            throw new RuntimeException("'{$commit}' isn't a commit.");
        }
        $dir = sys_get_temp_dir().'/server-kit-build-'.substr($commit, 0, 12).'-'.getmypid();
        $this->run(['git', 'cat-file', '-e', "{$commit}^{commit}"], $this->project, fail: false)
            || $this->run(['git', 'fetch', '--quiet', 'origin'], $this->project, 'git fetch origin');
        $this->run(['git', 'worktree', 'add', '--quiet', '--detach', '--force', $dir, $commit], $this->project, 'git worktree add');

        try {
            return $this->buildIn($dir, $env, $step, 'a clean checkout of '.substr($commit, 0, 7));
        } finally {
            $this->run(['git', 'worktree', 'remove', '--force', $dir], $this->project, fail: false);
        }
    }

    /**
     * True when this project's own folder is exactly $commit: on it, nothing changed, nothing new that git
     * doesn't ignore. Then a build there is the same as a build of a clean checkout, and it already has
     * its vendor/ and node_modules/ (a clean checkout has neither, so a build that reads vendor/ fails there).
     */
    public function canBuildHere(string $commit): bool
    {
        if (! preg_match('/^[0-9a-f]{7,40}$/', $commit)) {
            return false;
        }
        $head = new Process(['git', 'rev-parse', 'HEAD'], $this->project);
        $status = new Process(['git', 'status', '--porcelain'], $this->project);

        return $head->run() === 0 && $status->run() === 0
            && str_starts_with(trim($head->getOutput()), $commit) && trim($status->getOutput()) === '';
    }

    /**
     * Build in this project's own folder (see canBuildHere). The server's VITE_* values go in the build's
     * environment, not into a .env file here: yours is left alone. The packages are installed only when
     * node_modules/ is missing. Writes the build folder (public/build), which git ignores.
     *
     * @param  callable(string): void  $step
     * @return array{archive: string, files: int, bytes: int}
     */
    public function buildHere(string $commit, string $env, callable $step): array
    {
        return $this->buildIn($this->project, $env, $step, 'your project folder, clean at '.substr($commit, 0, 7), inPlace: true);
    }

    /**
     * Build a folder on this computer that is not a git checkout (a source folder): a copy of it, without
     * what .gitignore lists, in a temporary folder.
     *
     * @param  callable(string): void  $step
     * @return array{archive: string, files: int, bytes: int}
     */
    public function buildFolder(string $folder, string $env, callable $step): array
    {
        $dir = sys_get_temp_dir().'/server-kit-build-folder-'.getmypid();
        $this->run(['rm', '-rf', $dir], sys_get_temp_dir(), fail: false);
        $this->run(['rsync', '-a', '--filter=:- .gitignore', '--exclude=.git/', '--exclude=node_modules/', '--exclude=/vendor/', '--exclude=/.env', rtrim($folder, '/').'/', "{$dir}/"], sys_get_temp_dir(), 'rsync', 300);

        try {
            return $this->buildIn($dir, $env, $step, 'a copy of the folder');
        } finally {
            $this->run(['rm', '-rf', $dir], sys_get_temp_dir(), fail: false);
        }
    }

    /** @return array{archive: string, files: int, bytes: int} */
    private function buildIn(string $dir, string $env, callable $step, string $where, bool $inPlace = false): array
    {
        $values = null;
        if ($inPlace) {
            // Not written to your own .env: Vite reads VITE_* from the environment too.
            $values = [];
            foreach (preg_split('/\R/', $env) ?: [] as $line) {
                if (preg_match('/^(VITE_[A-Za-z0-9_]*)=(.*)$/', trim($line), $m)) {
                    $values[$m[1]] = trim($m[2], '"\'');
                }
            }
        } else {
            file_put_contents("{$dir}/.env", $env);
        }
        $install = (string) ($this->settings['install'] ?? (is_file("{$dir}/package-lock.json") ? 'npm ci' : 'npm install'));
        $path = preg_match('/\b(npm|npx)\b/', $install.' '.($this->settings['build'] ?? 'npm run build')) ? self::nodePath() : null;
        $env = $path === null ? null : ['PATH' => $path];
        if ($values !== null && $values !== []) {
            $env = ($env ?? []) + $values;
        }
        if (! $inPlace || ! is_dir("{$dir}/node_modules")) {
            $step("{$install} (in {$where})");
            $this->run(['sh', '-c', $install], $dir, $install, 900, env: $env);
        }
        $build = (string) ($this->settings['build'] ?? 'npm run build');
        $step($inPlace ? "{$build} (in {$where})" : $build);
        $this->run(['sh', '-c', $build], $dir, $build, 900, env: $env);

        $folder = "{$dir}/".$this->folder();
        if (! is_file("{$folder}/manifest.json") && ! is_file("{$folder}/.vite/manifest.json")) {
            throw new RuntimeException("{$build} made no ".$this->folder().'/manifest.json: is app.assets.folder right?');
        }
        $archive = tempnam(sys_get_temp_dir(), 'server-kit-assets-');
        $this->run(['tar', '-C', $folder, '--exclude=./hot', '-czf', $archive, '.'], $dir, 'tar');
        $files = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files += $file->isFile() && $file->getPathname() !== "{$folder}/hot" ? 1 : 0;
        }

        return ['archive' => $archive, 'files' => $files, 'bytes' => (int) filesize($archive)];
    }

    /**
     * In WSL, an npm found under /mnt/ is Windows' own and can't build in a Linux
     * folder. Then nvm's newest Node is put first on PATH (a terminal opened before
     * nvm was installed doesn't have it yet). Null: PATH is fine as it is.
     */
    public static function nodePath(?string $path = null, ?string $nvm = null): ?string
    {
        $path ??= (string) getenv('PATH');
        $npm = null;
        foreach (explode(':', $path) as $dir) {
            if ($dir !== '' && is_file("{$dir}/npm")) {
                $npm = "{$dir}/npm";
                break;
            }
        }
        if ($npm === null || ! str_starts_with($npm, '/mnt/')) {
            return null;
        }

        $nvm ??= (getenv('NVM_DIR') ?: getenv('HOME').'/.nvm');
        $bins = array_filter(glob("{$nvm}/versions/node/v*/bin") ?: [], fn (string $bin) => is_file("{$bin}/npm"));
        usort($bins, fn (string $a, string $b) => version_compare(basename(dirname($b)), basename(dirname($a))));
        if ($bins === []) {
            throw new RuntimeException("the npm found is Windows' ({$npm}): install Node in WSL itself (e.g. with nvm), then deploy again");
        }

        return $bins[0].':'.$path;
    }

    /** Run a command; throw with its last lines when it fails (unless $fail is false: then just say). */
    private function run(array $command, string $cwd, string $what = '', int $timeout = 120, bool $fail = true, ?array $env = null): bool
    {
        $process = new Process($command, $cwd, $env, null, $timeout);
        $process->run();
        if ($process->isSuccessful() || ! $fail) {
            return $process->isSuccessful();
        }
        $lines = array_slice(array_filter(array_map('trim', preg_split('/\R/', $process->getErrorOutput()."\n".$process->getOutput()))), -8);
        $code = (int) $process->getExitCode();
        $why = match (true) {
            $code === 127 => 'command not found',
            $code === 137 => 'killed, probably out of memory',
            $process->hasBeenSignaled() => 'stopped by signal '.$process->getTermSignal(),
            default => "exit code {$code}",
        };
        $node = new Process(['sh', '-c', 'command -v node >/dev/null 2>&1 && echo "node $(node -v) at $(command -v node)" || echo "no node on the PATH"'], $cwd, $env);
        $node->run();

        throw new RuntimeException("{$what} failed ({$why}; ".trim($node->getOutput()).')'
            .($lines === [] ? ': it printed nothing' : ":\n".implode("\n", $lines)), $code);
    }
}
