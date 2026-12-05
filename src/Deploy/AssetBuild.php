<?php

namespace PaulBonnette\ServerKit\Deploy;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The front-end build (Vite) for one commit, made on this computer: a clean
 * checkout of exactly that commit (git worktree) in a temporary folder, its
 * packages installed and the build run there, so the files match the code on
 * the server whatever is in your working copy. The built folder is then packed
 * for upload. The checkout is removed afterwards.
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
            file_put_contents("{$dir}/.env", $env);
            $install = (string) ($this->settings['install'] ?? (is_file("{$dir}/package-lock.json") ? 'npm ci' : 'npm install'));
            if (preg_match('/\b(npm|npx)\b/', $install.' '.($this->settings['build'] ?? 'npm run build'))) {
                self::windowsNpm();
            }
            $step("{$install} (in a clean checkout of ".substr($commit, 0, 7).')');
            $this->run(['sh', '-c', $install], $dir, $install, 900);
            $build = (string) ($this->settings['build'] ?? 'npm run build');
            $step($build);
            $this->run(['sh', '-c', $build], $dir, $build, 900);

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
        } finally {
            $this->run(['git', 'worktree', 'remove', '--force', $dir], $this->project, fail: false);
        }
    }

    /** In WSL, an npm found under /mnt/ is Windows' own: it can't build in a Linux folder. */
    private static function windowsNpm(): void
    {
        if (! str_contains(strtolower((string) @file_get_contents('/proc/version')), 'microsoft')) {
            return;
        }
        $npm = trim((string) shell_exec('command -v npm 2>/dev/null'));
        if (str_starts_with($npm, '/mnt/')) {
            throw new RuntimeException("the npm found is Windows' ({$npm}): install Node in WSL itself (e.g. with nvm), then deploy again");
        }
    }

    /** Run a command; throw with its last lines when it fails (unless $fail is false: then just say). */
    private function run(array $command, string $cwd, string $what = '', int $timeout = 120, bool $fail = true): bool
    {
        $process = new Process($command, $cwd, null, null, $timeout);
        $process->run();
        if ($process->isSuccessful() || ! $fail) {
            return $process->isSuccessful();
        }
        $lines = array_slice(array_filter(array_map('trim', preg_split('/\R/', $process->getErrorOutput()."\n".$process->getOutput()))), -5);
        $hint = $process->getExitCode() === 127 ? ' (not installed on this computer?)' : '';

        throw new RuntimeException("{$what} failed{$hint}: ".implode(' | ', $lines));
    }
}
