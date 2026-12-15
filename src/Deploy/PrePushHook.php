<?php

namespace PaulBonnette\ServerKit\Deploy;

use Symfony\Component\Process\Process;

/**
 * git's pre-push hook for a project: a few lines that hand what is being pushed to
 * `php artisan server:check --push`, so the rules stay in server-kit. It lives only on this
 * computer (git doesn't send hooks), and `git push --no-verify` skips it.
 */
final class PrePushHook
{
    public const INSTALLED = 'installed';

    public const MISSING = 'missing';

    /** A pre-push hook that isn't server-kit's. */
    public const OTHER = 'other';

    public const NO_GIT = 'no-git';

    public const MARKER = 'server-kit:hook';

    public function __construct(private readonly string $project) {}

    /** The hook runs server-kit from the project itself: without it there, it could only block pushes. */
    public function canRun(): bool
    {
        return is_dir("{$this->project}/vendor/paulbonnette/server-kit");
    }

    /** The hook's file, or null when the project isn't a git repository of its own. */
    public function file(): ?string
    {
        if (! file_exists("{$this->project}/.git") && ($this->git('rev-parse', '--show-prefix') ?? '') === '') {
            return null;
        }
        $hooks = $this->git('rev-parse', '--git-path', 'hooks');
        if ($hooks === null || $hooks === '') {
            return null;
        }

        return (str_starts_with($hooks, '/') ? $hooks : "{$this->project}/{$hooks}").'/pre-push';
    }

    public function state(): string
    {
        $file = $this->file();
        if ($file === null) {
            return self::NO_GIT;
        }
        if (! is_file($file)) {
            return self::MISSING;
        }

        // git ignores a hook it can't run.
        if (! str_contains((string) file_get_contents($file), self::MARKER)) {
            return is_executable($file) ? self::OTHER : self::MISSING;
        }

        return is_executable($file) ? self::INSTALLED : self::MISSING;
    }

    /** Null when installed, else why not and what to do. An existing hook of another kind is left alone. */
    public function install(): ?string
    {
        $state = $this->state();
        if ($state === self::NO_GIT) {
            return "{$this->project} isn't a git repository: run git init there first.";
        }
        if ($state === self::OTHER || (is_file($file = (string) $this->file()) && ! str_contains((string) file_get_contents($file), self::MARKER))) {
            return "There is already a pre-push hook ({$this->file()}), so it was left alone. To add the check, put this line at its start:\n  ".self::line();
        }
        $shared = $this->git('config', '--global', '--get', 'core.hooksPath');
        if ($shared !== null && $shared !== '' && $this->git('config', '--local', '--get', 'core.hooksPath') === null) {
            return "git uses one hooks folder for all your repositories (core.hooksPath = {$shared}), so server-kit won't write into it. Add this line to its pre-push:\n  ".self::line();
        }
        if (! is_dir(dirname($file))) {
            @mkdir(dirname($file), 0755, true);
        }
        if (@file_put_contents($file, $this->script()) === false || ! @chmod($file, 0755)) {
            return "Couldn't write {$file}: check who owns that folder.";
        }

        return null;
    }

    /** True when server-kit's hook was there and is gone. */
    public function remove(): bool
    {
        $file = $this->file();

        return $file !== null && is_file($file) && str_contains((string) file_get_contents($file), '# '.self::MARKER.' (written by server-kit)') && unlink($file);
    }

    private static function line(): string
    {
        return 'php artisan server:check --push "$@" || exit 1   # '.self::MARKER.' (it reads git\'s list of pushed commits)';
    }

    private function script(): string
    {
        $folder = escapeshellarg('./'.($this->git('rev-parse', '--show-prefix') ?? ''));
        $marker = self::MARKER;

        return <<<SH
        #!/bin/sh
        # {$marker} (written by server-kit)
        # Checks what you push (PHPStan, Pint, tests) first. Remove it: composer server hooks remove
        unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_PREFIX
        cd {$folder} || exit 1
        [ -f artisan ] || exit 0
        if [ ! -d vendor/paulbonnette/server-kit ]; then
          echo "server-kit isn't installed here, so this push can't be checked. Run: composer install   (or skip once: git push --no-verify)" >&2
          exit 1
        fi
        command -v php >/dev/null || { echo "php isn't found, so this push can't be checked. Push from where the project's PHP is, or skip once: git push --no-verify" >&2; exit 1; }
        exec php artisan server:check --push "\$@"

        SH;
    }

    private function git(string ...$args): ?string
    {
        if (! is_dir($this->project)) {
            return null;
        }
        $process = new Process(['git', ...$args], $this->project, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false]);

        return $process->run() === 0 ? trim($process->getOutput()) : null;
    }
}
