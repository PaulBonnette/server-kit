<?php

namespace PaulBonnette\ServerKit\Deploy;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Checks\PushHook;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\Server;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Keeps .env and its copies out of a project's git: which ones .gitignore lets through, which are tracked, and which
 * were committed once with a secret that is still in use. Values are only compared, never returned.
 */
final class GitIgnore
{
    /** Copies people make themselves. Deploy leaves them on the server, but git must never have them. */
    public const BY_HAND = ['.env.bak', '.env.old', '.env.backup'];

    /** Settings whose value is a secret, by name. */
    private const SECRET = '/(KEY|TOKEN|SECRET|PASS|TOPIC|DSN|WEBHOOK|CREDENTIAL|BASIC_AUTH)/';

    public function __construct(private readonly string $dir) {}

    /** The git project on this computer a server's code comes from, or null when it isn't here. */
    public static function of(Server $server): ?self
    {
        $source = Source::of($server);
        $home = (string) ($server->setting('home', '') ?: Project::path());
        $dir = $source->isFolder() ? $source->folder($home) : (PushHook::deploys($server, $home) ? $home : null);

        return $dir !== null && file_exists("{$dir}/.git") ? new self($dir) : null;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** @return list<string> file name patterns that must not be in git */
    public static function patterns(): array
    {
        return ['.env', ...self::BY_HAND, ...DeployScripts::EDITOR_COPIES];
    }

    /** Names a pattern stands for, to ask git about. @return list<string> */
    public static function samples(string $pattern): array
    {
        return str_contains($pattern, '[a-z]')
            ? array_map(fn ($c) => str_replace('[a-z]', $c, $pattern), ['p', 'o', 'n'])
            : [str_replace('[0-9]*', '1', $pattern)];
    }

    /**
     * The lines .gitignore needs. Only the project's own rules count: another computer doesn't have yours.
     *
     * @param  string|null  $commit  as it is in this commit; null: as it is in the folder now
     * @return list<string>
     */
    public function missing(?string $commit = null): array
    {
        if ($commit !== null) {
            return $this->missingIn($commit);
        }
        $samples = [];
        foreach (self::patterns() as $pattern) {
            foreach (self::samples($pattern) as $name) {
                $samples[$name] = $pattern;
            }
        }
        $git = $this->git(['-c', 'core.excludesFile=/dev/null', 'check-ignore', '--no-index', '-z', '--stdin'], implode("\0", array_keys($samples))."\0");
        if ($git->getExitCode() > 1) {
            return [];   // git can't say (0: some are ignored, 1: none)
        }
        $ignored = array_filter(explode("\0", $git->getOutput()));

        return array_values(array_unique(array_map(
            fn ($p) => str_starts_with($p, '#') ? '\\'.$p : $p,   // a line that starts with # is a comment
            array_diff_key($samples, array_flip($ignored)),
        )));
    }

    /** The .gitignore files of a commit, from the repository's root down to the project, asked in an empty repository. */
    private function missingIn(string $commit): array
    {
        $prefix = trim($this->git(['rev-parse', '--show-prefix'])->getOutput(), "/\n");
        $dir = sys_get_temp_dir().'/server-kit-ignore-'.bin2hex(random_bytes(6));
        if (! @mkdir($prefix === '' ? $dir : "{$dir}/{$prefix}", 0700, true)) {
            return [];
        }
        try {
            $asked = new self($dir);
            $asked->git(['init', '--quiet', '--template=']);
            $at = '';
            foreach (['', ...($prefix === '' ? [] : explode('/', $prefix))] as $folder) {
                $at .= $folder === '' ? '' : "{$folder}/";
                $file = $this->git(['cat-file', 'blob', "{$commit}:{$at}.gitignore"]);
                if ($file->isSuccessful()) {
                    file_put_contents("{$dir}/{$at}.gitignore", $file->getOutput());
                }
            }

            return (new self($prefix === '' ? $dir : "{$dir}/{$prefix}"))->missing();
        } finally {
            (new Process(['rm', '-rf', $dir]))->run();
        }
    }

    /**
     * Files with secrets in the commits up to this one that the remote doesn't have, also those deleted again later.
     *
     * @return array<string, string> file => the (short) commit it is in
     */
    public function unpushed(string $commit, ?string $remote = null): array
    {
        $files = [];
        foreach ($this->offending($commit, $remote) as [$in, $file]) {
            $files[$file] = $in;
        }

        return $files;
    }

    /** Are they all in this one commit? */
    public function onlyIn(string $commit, ?string $remote = null): bool
    {
        $short = trim($this->git(['rev-parse', '--short', $commit])->getOutput());

        return array_filter($this->offending($commit, $remote), fn ($o) => $o[0] !== $short) === [];
    }

    /** The commit before the first of them, or null when that is the project's first. */
    public function before(string $commit, ?string $remote = null): ?string
    {
        $all = $this->offending($commit, $remote);
        $parent = $all === [] ? null : $this->git(['rev-parse', '--short', '--verify', '--quiet', $all[count($all) - 1][0].'^']);

        return $parent !== null && $parent->isSuccessful() ? trim($parent->getOutput()) : null;
    }

    /** @return list<array{0: string, 1: string}> [short commit, file], newest first */
    private function offending(string $commit, ?string $remote): array
    {
        $known = $remote !== null && in_array($remote, explode("\n", trim($this->git(['remote'])->getOutput())), true) ? "--remotes={$remote}" : '--remotes';
        $log = $this->git(['-c', 'core.quotePath=false', 'log', $commit, '--not', $known, '--topo-order', '--no-renames', '--diff-filter=AM', '--name-only', '--relative', '--format=commit %h', '--', ...self::pathspecs()])->getOutput();
        $found = [];
        $in = '';
        foreach (array_filter(explode("\n", $log)) as $line) {
            if (preg_match('/^commit ([0-9a-f]+)$/', $line, $m)) {
                $in = $m[1];
            } else {
                $found[] = [$in, $line];
            }
        }

        return $found;
    }

    /** Add what is missing at the end of .gitignore. @return list<string>|null the lines added; null when it can't be written */
    public function add(): ?array
    {
        $missing = $this->missing();
        if ($missing === []) {
            return [];
        }
        $file = "{$this->dir}/.gitignore";
        $now = is_file($file) ? (string) file_get_contents($file) : '';
        $text = ($now === '' || str_ends_with($now, "\n") ? '' : "\n")
            .($now === '' ? '' : "\n")."# .env and the copies editors make of it: they hold its secrets\n".implode("\n", $missing)."\n";

        return @file_put_contents($file, $text, FILE_APPEND) === false ? null : $missing;
    }

    /** @return list<string> files git tracks now that hold secrets */
    public function tracked(): array
    {
        return array_values(array_filter(explode("\0", $this->git(['ls-files', '-z', '--', ...self::pathspecs()])->getOutput())));
    }

    /** Where the project is pushed to, or null. */
    public function remote(): ?GitRemote
    {
        $origin = $this->git(['config', '--get', 'remote.origin.url']);

        return $origin->isSuccessful() ? GitRemote::parse(trim($origin->getOutput())) : null;
    }

    /** Can anyone open the project on GitHub? Asked without logging in, as a stranger would. Null: not GitHub, or no answer. */
    public function isPublic(): ?bool
    {
        $remote = $this->remote();
        if ($remote === null || ! $remote->isGitHub()) {
            return null;
        }
        try {
            $status = Http::timeout(10)->withOptions(['allow_redirects' => true])->head('https://github.com/'.$remote->path)->status();
        } catch (\Throwable) {
            return null;
        }

        return match ($status) {
            200 => true,
            404 => false,   // what GitHub says for a private one
            default => null,
        };
    }

    /** @return list<string> files with secrets in any commit that was pushed, also those removed since */
    public function pushed(): array
    {
        return array_values(array_unique($this->versions(true)));
    }

    /** @return array<string, string> version (git's id for the content) => file */
    private function versions(bool $pushed): array
    {
        $log = $this->git(['-c', 'core.quotePath=false', 'log', $pushed ? '--remotes=origin' : '--all', '--raw', '--no-abbrev', '--no-renames', '--diff-filter=AM', '--format=', '--', ...self::pathspecs()])->getOutput();
        preg_match_all('/^:\d+ \d+ [0-9a-f]+ ([0-9a-f]+) [AM]\t(.+)$/m', $log, $found, PREG_SET_ORDER);

        return array_column($found, 2, 1);
    }

    /**
     * Secrets in any version of those files git ever had that this computer's .env still uses.
     *
     * @param  bool  $pushed  only versions that were pushed to origin
     * @return array<string, string> setting's name => the file it is in
     */
    public function stillUsed(bool $pushed = false): array
    {
        $now = is_file("{$this->dir}/.env") ? self::secrets((string) file_get_contents("{$this->dir}/.env")) : [];
        if ($now === []) {
            return [];
        }
        $found = [];
        foreach (array_slice($this->versions($pushed), 0, 50, true) as $blob => $file) {
            // An editor's own format has the lines between zero bytes.
            foreach (self::secrets(str_replace("\0", "\n", $this->git(['cat-file', 'blob', (string) $blob])->getOutput())) as $key => $values) {
                if (array_intersect($values, $now[$key] ?? []) !== []) {
                    $found[$key] ??= $file;
                }
            }
        }
        ksort($found);

        return $found;
    }

    /** @return array<string, list<string>> name => the values it has */
    private static function secrets(string $env): array
    {
        preg_match_all('/^([A-Z][A-Z0-9_]*)=([^\r\n]*)/m', $env, $lines, PREG_SET_ORDER);
        $secrets = [];
        foreach ($lines as [, $key, $value]) {
            $value = trim($value, " \t\"'");
            if (preg_match(self::SECRET, $key) && strlen($value) >= 8 && ! str_contains($value, '${') && ! in_array(strtolower($value), ['password', 'changeme'], true)) {
                $secrets[$key][] = $value;
            }
        }

        return $secrets;
    }

    /** In any folder of the project. @return list<string> */
    private static function pathspecs(): array
    {
        return array_map(fn ($p) => ":(glob)**/{$p}", self::patterns());
    }

    private function git(array $args, ?string $input = null): Process
    {
        $process = new Process(['git', ...$args], $this->dir, null, $input, 30);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            // a huge history: what was read so far counts
        }

        return $process;
    }
}
