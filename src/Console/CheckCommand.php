<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\CheckTimings;
use PaulBonnette\ServerKit\Deploy\PreDeployChecks;
use PaulBonnette\ServerKit\Deploy\PushGuard;
use PaulBonnette\ServerKit\Deploy\Standards;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use Symfony\Component\Process\Process;

/**
 * PHPStan, Pint and the tests on a committed copy of this project: by hand (the latest commit), or
 * as git's pre-push hook (--push, which reads from git what is being pushed).
 */
class CheckCommand extends Command
{
    use ReportsChecks;

    protected $signature = 'server:check
        {remote? : Given by git to the hook}
        {url? : Given by git to the hook}
        {--push : Check the commits git is about to push (used by the pre-push hook)}';

    protected $description = 'Run PHPStan, Pint and the tests on what you committed';

    public function handle(ServerRepository $servers): int
    {
        $project = Project::path();
        $standards = Standards::from(fn (string $key, mixed $default) => config("server-kit.{$key}", $default));

        if ($this->option('push')) {
            $pushed = self::pushed((string) stream_get_contents(STDIN));
        } else {
            $head = new Process(['git', 'rev-parse', 'HEAD'], $project);
            if ($head->run() !== 0) {
                $this->components->error("There is no commit here to check. In {$project}: git init, git add, git commit.");

                return self::FAILURE;
            }
            $pushed = [trim($head->getOutput()) => null];
        }

        // First, and also when the tests are skipped: secrets can't be taken back once they are pushed.
        if ($this->option('push')) {
            foreach ($pushed as $commit => $branches) {
                $problem = PushGuard::problem($project, (string) $commit, (string) $this->argument('remote'), $branches !== []);
                if ($problem !== null) {
                    $this->newLine();
                    $this->components->error("Nothing was pushed: {$problem[0]}");
                    $this->line("  <fg=cyan>→ Fix</>  {$problem[1]}");

                    return self::FAILURE;
                }
            }
        }

        // Set by deploy for the push it makes: 0 skips the check, 1 leaves out the tests.
        $asked = getenv('SERVER_KIT_TESTING');
        if ($this->option('push') && $asked === '0') {
            $this->line('  <fg=yellow>!</> Testing skipped: nothing was checked.');

            return self::SUCCESS;
        }
        $timings = new CheckTimings;
        $deployed = self::deployedBranches($servers);
        foreach ($pushed as $commit => $branches) {
            $commit = (string) $commit;
            // By hand: everything. On a push: the tests only for branches that get deployed.
            $tests = ($branches === null || array_intersect($branches, $deployed) !== []) && $asked !== '1';
            $this->newLine();
            $this->line('<options=bold>▸ server-kit is checking '.substr($commit, 0, 7).($branches === null ? ' (your latest commit)' : ' before it is pushed').'</>');
            if (! $tests && $standards->tests) {
                $this->line('  <fg=green>✓</> <fg=gray>No tests for this branch: they run on pushes to '.implode(', ', $deployed).' (and at deploy).</>');
            }

            $setting = config('server-kit.app.before_deploy', 'auto');
            try {
                $declared = self::committed($project, $commit);
                $ci = PreDeployChecks::ciRequired($declared === false ? $setting : $declared) !== null;
                if ($ci && $tests) {
                    // GitHub can't have tested a commit it doesn't have yet.
                    $this->line('  <fg=green>✓</> <fg=gray>Tests run in CI once it is pushed; deploy requires them to have passed.</>');
                    $tests = false;
                }
                $assets = config('server-kit.app.assets');
                $failure = (new PreDeployChecks($project))->onProgress($this->checkProgress())->run(['commit' => $commit], $setting, is_array($assets) ? $assets : null,
                    $this->checkStep(), $this->checkOutput(), null, $standards, $project, $tests);
            } catch (\RuntimeException $e) {
                $this->closeCheckLine();
                $this->components->error("Couldn't check the code".($this->option('push') ? ', so nothing was pushed' : '').": {$e->getMessage()}");

                return self::FAILURE;
            }
            if ($failure !== null) {
                $this->reportFailure($failure, $this->option('push') ? 'nothing was pushed' : 'this commit would not be deployed', $this->option('push') ? 'push' : 'check', $project);

                return self::FAILURE;
            }
            $this->line('  <fg=green>✓</> passed');
            $timings->markPassed($project, $commit, $tests && $standards->tests ? 2 : 1);   // deploy of this commit won't repeat it
        }

        return self::SUCCESS;
    }

    /**
     * git's lines to a pre-push hook: local ref, local commit, remote ref, remote commit.
     *
     * @return array<string, list<string>> commit => the branches it goes to (deletions left out)
     */
    public static function pushed(string $lines): array
    {
        $pushed = [];
        foreach (preg_split('/\R/', trim($lines)) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            if (count($parts) !== 4 || trim($parts[1], '0') === '') {
                continue;
            }
            $pushed[$parts[1]] ??= [];
            if (str_starts_with($parts[2], 'refs/heads/')) {
                $pushed[$parts[1]][] = substr($parts[2], strlen('refs/heads/'));
            }
        }

        return $pushed;
    }

    /** What the commit's composer.json says to run (see PreDeployChecks::declared). */
    private static function committed(string $project, string $commit): mixed
    {
        $show = new Process(['git', 'show', "{$commit}:./composer.json"], $project);
        if ($show->run() !== 0) {
            return false;
        }
        $mine = json_decode($show->getOutput(), true)['extra']['server-kit'] ?? null;

        return is_array($mine) && array_key_exists('before_deploy', $mine) ? $mine['before_deploy'] : false;
    }

    /** @return list<string> the branches servers deploy: main and master when there are none yet */
    private static function deployedBranches(ServerRepository $servers): array
    {
        try {
            $branches = array_values(array_unique(array_map(fn ($s) => $s->branch, array_filter($servers->all(), fn ($s) => $s->app === 'laravel'))));
        } catch (\InvalidArgumentException) {
            $branches = [];   // a mistake in .env is told by the commands that need servers
        }

        return $branches ?: ['main', 'master'];
    }
}
