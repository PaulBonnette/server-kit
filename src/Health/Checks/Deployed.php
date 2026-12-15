<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use Symfony\Component\Process\Process;

/**
 * The server has the latest of its branch: the commit its clone is at (read on
 * the server) against the branch on this project's origin (asked from this
 * computer, once per branch). Warns when it's behind, so a forgotten deploy
 * shows in health --list. Commits that only change development packages
 * (composer.lock's packages-dev, which composer install --no-dev never puts on
 * the server) don't count: the site would be the same after a deploy. Skipped for a server that runs another project's
 * code than this one's, and before the first deploy.
 */
class Deployed extends Check
{
    /** branch => commit on origin, or null when origin couldn't be asked */
    private static array $origin = [];

    public function name(): string { return 'deployed'; }

    public function category(): string { return 'laravel'; }

    public function applies(Server $server): bool
    {
        return $server->path !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server deploy --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        $path = self::arg((string) $server->path);

        return <<<SH
        d={$path}
        [ -d "\$d/current" ] && d="\$d/current"
        if asroot test -d "\$d/.git"; then
          echo "commit=\$(asroot git -c safe.directory='*' -C "\$d" rev-parse HEAD 2>/dev/null)"
          echo "remote=\$(asroot git -c safe.directory='*' -C "\$d" config --get remote.origin.url 2>/dev/null)"
        else
          echo "commit="
        fi
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (\PaulBonnette\ServerKit\Deploy\Source::of($server)->isFolder()) {
            return Result::skip('copied from a folder on this computer: there is no git commit to compare');
        }
        \PaulBonnette\ServerKit\Project::use($server);
        $p = $output->pairs();
        $here = $p['commit'] ?? '';
        if ($here === '') {
            return Result::skip('not deployed yet');
        }
        $project = self::project();
        $theirs = self::repo($p['remote'] ?? '');
        if ($project === null || $theirs === null || $theirs !== self::repo($project)) {
            return Result::skip('runs '.($theirs ?? 'another project').', not this project: run health from its project to compare');
        }

        $origin = self::originCommit($server->branch);
        if ($origin === null) {
            return Result::skip("couldn't ask origin for {$server->branch}");
        }
        if ($here === $origin) {
            return Result::ok("up to date: ".substr($here, 0, 7).", the same as {$server->branch} on origin");
        }

        if (self::onlyDevPackages($here, $origin)) {
            return Result::ok('up to date: '.substr($here, 0, 7).", {$server->branch} on origin only changed development packages since (".substr($origin, 0, 7).')');
        }

        $count = new Process(['git', 'rev-list', '--count', "{$here}..{$origin}"], \PaulBonnette\ServerKit\Project::path());
        $count->run();
        $n = trim($count->getOutput());
        $behind = $count->isSuccessful() && ctype_digit($n) && $n !== '0'
            ? ($n === '1' ? '1 commit' : "{$n} commits").' behind'
            : 'not the latest';

        return Result::warn('out of date: '.substr($here, 0, 7)." is {$behind} {$server->branch} on origin (".substr($origin, 0, 7).')')
            ->withHint("Deploy it: composer server deploy {$server->name}");
    }

    /**
     * Whether everything between the two commits is development packages:
     * only composer.lock changed, and not its production packages. False when
     * this computer doesn't have both commits.
     */
    public static function onlyDevPackages(string $here, string $origin): bool
    {
        $files = new Process(['git', 'diff', '--name-only', $here, $origin], \PaulBonnette\ServerKit\Project::path());
        $files->run();
        if (! $files->isSuccessful() || preg_split('/\R/', trim($files->getOutput())) !== ['composer.lock']) {
            return false;
        }
        $packages = function (string $commit): ?array {
            $show = new Process(['git', 'show', "{$commit}:composer.lock"], \PaulBonnette\ServerKit\Project::path());
            $show->run();
            $lock = json_decode($show->getOutput(), true);

            return $show->isSuccessful() && is_array($lock) ? ($lock['packages'] ?? []) : null;
        };
        $before = $packages($here);

        return $before !== null && $before === $packages($origin);
    }

    /** This project's origin, or null. */
    private static function project(): ?string
    {
        $git = new Process(['git', 'config', '--get', 'remote.origin.url'], \PaulBonnette\ServerKit\Project::path());
        $git->run();

        return $git->isSuccessful() ? trim($git->getOutput()) : null;
    }

    /** "owner/repo" from any git URL (https, git@host:, a deploy key's host alias), or null. */
    public static function repo(string $url): ?string
    {
        return preg_match('#[:/]([^/:]+/[^/]+?)(?:\.git)?/?$#', trim($url), $m) ? strtolower($m[1]) : null;
    }

    private static function originCommit(string $branch): ?string
    {
        $key = \PaulBonnette\ServerKit\Project::path().' '.$branch;
        if (! array_key_exists($key, self::$origin)) {
            $git = new Process(['git', 'ls-remote', '--heads', 'origin', "refs/heads/{$branch}"], \PaulBonnette\ServerKit\Project::path(), ['GIT_TERMINAL_PROMPT' => '0'], null, 30);
            $git->run();
            self::$origin[$key] = preg_match('/^([0-9a-f]{40})\s/', $git->getOutput(), $m) ? $m[1] : null;
        }

        return self::$origin[$key];
    }
}
