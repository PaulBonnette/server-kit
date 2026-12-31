<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Deploy\AssetBuild;
use PaulBonnette\ServerKit\Deploy\CheckTimings;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\FinalChecks;
use PaulBonnette\ServerKit\Deploy\GitIgnore;
use PaulBonnette\ServerKit\Deploy\GitRemote;
use PaulBonnette\ServerKit\Deploy\PreDeployChecks;
use PaulBonnette\ServerKit\Deploy\PrePushHook;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Deploy\SiteCheck;
use PaulBonnette\ServerKit\Deploy\Source;
use PaulBonnette\ServerKit\Deploy\Standards;
use PaulBonnette\ServerKit\Deploy\Upload;
use PaulBonnette\ServerKit\Health\Checks\AppEnvironment;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\SecurityTxt;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\BasicAuth;
use PaulBonnette\ServerKit\Setup\Database;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\Reach;
use PaulBonnette\ServerKit\Setup\Redis;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Put this project on a server. The first time, it asks for what's missing
 * (app folder, domain), offers to set the server up, and gets the server
 * read access to the repository (a read-only deploy key) before cloning.
 * The deploy key, the clone and everything run in the app folder belong to
 * the app user (app.user), which has no sudo.
 *
 * The first time, the app's .env is made (an existing one is never touched).
 * Caddy, when it's the web server, is pointed at the domain each time.
 * Installing the app (composer, database, assets) is next.
 */
class DeployCommand extends Command
{
    use AsksReach;
    use AsksSource;
    use CommitsChanges;
    use FirstServer;
    use InItsProject;
    use PicksFromLists;
    use RemoteSteps;
    use ReportsChecks;
    use SwitchesRedis;
    use Targets;

    protected $signature = 'server:deploy
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--skip-tests : Deploy without running the tests (PHPStan and Pint still run): for tests that take long and you know pass}
        {--skip-ci : When the project asks for CI to have passed (before_deploy: ci), deploy without waiting for it}
        {--commit-and-push : Your code is ahead of origin: show what isn\'t there yet and, once you agree, commit all of it, push it, then deploy}
        {--commit : The same as --commit-and-push}
        {--yes : Don\'t ask: deploy what is on origin even with local changes, and give the server read-only access to the repository}';

    protected $description = 'Put this project on a server, once PHPStan, Pint and its tests pass';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'deploy')) {
            return self::FAILURE;
        }
        // Another project's server: deployed from that project. Only here are all the servers known.
        if (($problem = Provision::hostProblem($server, $servers->all())) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }
        // Checked first, said last: a domain Let's Encrypt can't reach doesn't stop the deploy, the warning ends it.
        $this->reachWarning = Provision::reachProblem($server);
        if (($code = $this->inItsProject($server)) !== null) {
            return $code;
        }

        Project::use($server);

        // 1. What the server needs to know, asked once and kept in .env.
        $server = $this->askOnce($server);
        if ($server === null) {
            return self::FAILURE;
        }
        if (($problem = Provision::hostProblem($server, $servers->all())) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }
        $this->reachWarning = Provision::reachProblem($server);   // again: the domain may have been given just now
        if ($server->app === 'laravel' && ($problem = Server::aliasProblem($server->name)) !== null) {
            // The alias names the app's database and its user.
            $this->components->error("{$problem} Rename the server first: composer server rename --old={$server->name} --new=NAME");

            return self::FAILURE;
        }

        // 2. The code comes from the server's source (SERVER_KIT_n_SOURCE): a folder on this computer, a git
        //    repository, or this project's own git remote 'origin'.
        $source = Source::of($server);
        $folder = $source->isFolder() ? $this->sourceFolder($source) : null;
        if ($source->isFolder() && $folder === null) {
            return self::FAILURE;
        }
        $external = $source->isGit() && ! $this->isThisProject($source);   // another repository than this project's
        $repo = null;
        $commit = null;
        // This project's own code, while on another branch than the one the server deploys: a menu, not a dead end.
        if ($folder === null && ! $external && ($server = $this->branchMenu($server)) === null) {
            return self::FAILURE;
        }
        $this->ignoreEnvCopies($server);   // after a switch of branch, which an edited .gitignore could stop
        $this->askTesting($server);
        if (($server = $this->askReach($server)) === null) {
            return self::FAILURE;
        }
        if ($this->commitAndPush() && ($folder !== null || $external)) {
            $this->components->error("--commit-and-push is for this project's own repository, and {$server->name} gets its code from {$source->value}. Commit there, then: composer server deploy {$server->name}");

            return self::FAILURE;
        }
        if ($this->commitAndPush() && ! $this->commitChanges($server->branch)) {
            return self::FAILURE;
        }
        if ($folder === null) {
            $repo = $external ? $source->remote() : $this->repository();
            if ($repo === null) {
                return self::FAILURE;
            }
            $commit = $external ? $this->commitOn((string) $source->value, $server) : $this->branchOnOrigin($server);   // what the server gets
            if ($commit === null) {
                return self::FAILURE;
            }
        }
        // This project's own code: what isn't on origin yet is offered, not left out silently.
        if ($folder === null && ! $external && ($commit = $this->deployMenu($commit, $server)) === null) {
            return self::FAILURE;
        }
        $this->say($repo, $server, $commit, $external, $folder);
        if (($problem = self::configProblem($this->laravel->configPath('server-kit.php'))) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }
        // The project's tests and PHPStan must pass for what is about to go there.
        if ($server->app === 'laravel' && ! $this->checks($server, $commit, $external, $folder, $repo)) {
            return self::FAILURE;
        }

        // 3. Is the server set up? A Python project gets its own user and folder first.
        if ($server->app === 'python' && $this->remote($ssh, $server, PythonDeploy::prepare($server)) === null) {
            return self::FAILURE;
        }
        $probe = $this->probe($ssh, $server);
        if ($probe === null) {
            return self::FAILURE;
        }
        $missing = $server->app === 'laravel'
            ? in_array('no', [$probe['has_'.(Provision::webServer($server) ?? 'php')] ?? 'no', $probe['has_php'], $probe['has_git']], true)
            : $probe['has_git'] === 'no';
        if ($probe['root'] === 'yes' || $missing) {
            $this->newLine();
            $this->line("<fg=yellow>!</> <options=bold>{$server->name}</> isn't set up yet".($probe['root'] === 'yes' ? ' (logged in as root)' : '').'.');
            if (! $this->yesNo('Set it up now?')) {
                return self::FAILURE;
            }
            if ($this->call('server:setup', ['--server' => $server->name]) !== self::SUCCESS) {
                return self::FAILURE;
            }
            $server = $this->reload($server);
            $probe = $this->probe($ssh, $server);
            if ($probe === null) {
                return self::FAILURE;
            }
        }

        // Is another site already serving this domain and port (an alias changed in .env leaves the old one)?
        if ($server->app === 'laravel' && ! $this->siteIsFree($ssh, $server)) {
            return self::FAILURE;
        }

        // 4. Get the code onto the server.
        $this->newLine();
        if ($folder !== null) {
            $this->line("<options=bold>▸ Copying {$folder} onto {$server->name}</>");
            if (! $this->upload($ssh, $server, $folder)) {
                return self::FAILURE;
            }
        } else {
            $this->line("<options=bold>▸ Getting {$server->branch}</> (".substr((string) $commit, 0, 7).") onto {$server->name}");
        }

        if ($folder !== null) {
            // copied above: no clone
        } elseif ($probe['folder'] === 'clone') {
            if ($this->remote($ssh, $server, DeployScripts::asUser(self::appUser($server), DeployScripts::update((string) $server->path, $server->branch, $commit)), timeout: 600) === null) {
                return self::FAILURE;
            }
        } elseif ($probe['folder'] === 'other') {
            $this->components->error("{$server->path} on {$server->name} has files in it but isn't a git clone. Empty it by hand, then deploy again.");

            return self::FAILURE;
        } else {
            $url = $this->access($ssh, $server, $repo);
            if ($url === null) {
                return self::FAILURE;
            }
            $app = self::appUser($server);
            if ($this->remote($ssh, $server, DeployScripts::folder((string) $server->path, $app)) === null
                || $this->remote($ssh, $server, DeployScripts::asUser($app, DeployScripts::cloneInto($url, (string) $server->path, $server->branch, $commit)), timeout: 600) === null) {
                return self::FAILURE;
            }
        }

        $path = $server->app === 'python' ? PythonDeploy::path($server) : (string) $server->path;
        if ($this->remote($ssh, $server, DeployScripts::asUser(self::appUser($server), DeployScripts::removeEditorCopies($path))) === null) {
            return self::FAILURE;
        }

        if ($server->app === 'python') {
            return $this->installPython($ssh, $server, $commit, $folder);
        }

        // 5. The app's .env, the first time only: production settings and a new APP_KEY.
        $env = null;
        if ($server->app === 'laravel' && ($env = $this->remote($ssh, $server, DeployScripts::env(
            (string) $server->path,
            Provision::appUser($server),
            self::envValues($server),
            database: $server->database(),
            username: $server->databaseUser(),
            password: ((string) $server->setting('app.database_password')) ?: null,
        ))) === null) {
            return self::FAILURE;
        }

        // 6. The web server (Caddy or nginx) serves the domain, which may have been given just now.
        if ($server->app === 'laravel') {
            $this->newLine();
            $this->line('<options=bold>▸ Setting up the web server</>');
        }
        if ($server->app === 'laravel' && in_array(Provision::webServer($server), ['caddy', 'nginx'], true) && $this->remote($ssh, $server, Provision::webServer($server) === 'nginx' ? Provision::nginx($server) : Provision::caddy($server), timeout: 900) === null) {
            return self::FAILURE;
        }

        // 7. Install: Composer, migrations, caches (as the app user), storage owners and modes, then PHP-FPM picks up the new code.
        if ($server->app === 'laravel') {
            $this->newLine();
            $this->line('<options=bold>▸ Installing it</>');
            if ($this->remote($ssh, $server, DeployScripts::database((string) $server->path, $server->name), timeout: 300) === null) {
                return self::FAILURE;
            }
            if ($this->remote($ssh, $server, DeployScripts::asUser(self::appUser($server), DeployScripts::install((string) $server->path, 'deploy', $server->name, (array) $server->setting('standards.php.extensions', []))), timeout: 1200) === null) {
                return self::FAILURE;
            }
            // Compiled views and caches made just now are the app user's: hand storage to PHP-FPM.
            if ($this->remote($ssh, $server, Provision::storagePermissions($server), timeout: 600) === null) {
                return self::FAILURE;
            }
        }

        // 8. Front-end assets: built here from the commit the server has, uploaded.
        if ($server->app === 'laravel' && ! $this->assets($ssh, $server, $folder, $external)) {
            return self::FAILURE;
        }
        if ($server->app === 'laravel' && $this->remote($ssh, $server, DeployScripts::reloadPhp()) === null) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->line('  <fg=green>✓</> Deployed '.($commit !== null ? substr($commit, 0, 7) : 'the folder')." to {$server->name} in {$server->path}.");
        if ($env !== null) {
            $this->envSummary($server, self::pairs($env));
        }

        // 9. Final checks: what the site needs is running, what a visitor gets, the certificate, the domain.
        if ($server->app !== 'laravel') {
            return self::SUCCESS;
        }
        $this->newLine();
        $this->line('<options=bold>▸ Final checks</>');
        $problems = $this->finalResults(FinalChecks::serviceResults((string) $this->remote($ssh, $server, FinalChecks::services($server), quiet: true), $server));
        $siteOk = $this->siteState($ssh, $server);
        $siteOk && $this->useRedis($ssh, $server);
        $problems += $this->finalExtras($server, $siteOk);
        $this->warnAboutReach();
        if ($siteOk) {
            $this->renewSecurityTxt($ssh, $server);
            $this->firstSitemap($ssh, $server);

            return $problems === 0 ? self::SUCCESS : self::FAILURE;
        }

        // The new code answers with a server error: go back to the deploy before it, unless migrations ran (that is for you to decide).
        if ($this->siteCode !== null && $this->siteCode >= 500 && $folder === null && $server->setting('app.rollback_on_failure', true)) {
            $this->newLine();
            $this->line('<fg=yellow>!</> The site fails with the new code: going back to the deploy before it.');
            $this->call('server:rollback', ['--server' => $server->name, '--yes' => true, '--auto' => true]);
        }

        return self::FAILURE;
    }

    /** What the early check found about the domain, said after everything else. */
    protected ?string $reachWarning = null;

    protected function warnAboutReach(): void
    {
        if ($this->reachWarning !== null) {
            [$what, $fix] = array_pad(preg_split('/ (?=Run: )/', $this->reachWarning, 2) ?: [], 2, '');
            $this->line('  <fg=yellow>!</> '.$what);
            $fix !== '' && $this->line('    '.$fix);
        }
    }

    /** The last HTTP status the site answered with after this deploy (null: no answer). */
    private ?int $siteCode = null;

    /** What .env says about Valkey (setup installed it): the app is switched once the site works. A problem here only warns: it works as before. */
    private function useRedis(Ssh $ssh, Server $server): void
    {
        $setting = (string) $server->setting('app.redis', '');
        if ($setting === '') {
            return;   // nothing said: whatever the app uses is its own business
        }
        if (Redis::of($server) === null && (self::pairs((string) $this->remote($ssh, $server, Redis::current($server), quiet: true))['ours'] ?? 'no') === 'no') {
            return;
        }
        $state = $this->switchRedis($ssh, $server, Redis::uses($server));
        if ($state === 'switched') {
            $this->line('  <fg=green>✓</> '.(Redis::of($server) === null ? 'the app uses its database again, as .env says' : Redis::label($server).' handles '.Redis::said(Redis::uses($server)).' from now on'));
        } elseif ($state === null) {
            $this->line("  <fg=yellow>!</> The site works, with the queues and cache it had. When that is put right: composer server deploy {$server->name}");
        }
    }

    /** security.txt has an end date: every deploy moves it. The site works, so a problem here only warns. */
    private function renewSecurityTxt(Ssh $ssh, Server $server): void
    {
        $contact = SecurityTxt::contact($server);
        if ($contact === null || ! SecurityTxt::appliesTo($server)) {
            return;
        }
        $problem = SecurityTxt::problem($contact) ?? (SecurityTxt::isEmail($contact) ? null : SecurityTxt::pageProblem($contact, $server));
        $made = $problem !== null ? null : self::pairs((string) $this->remote($ssh, $server, SecurityTxt::script($server, SecurityTxt::text($server, $contact, time())), quiet: true))['made'] ?? null;
        if ($made === 'yes') {
            $this->line("  <fg=green>✓</> security.txt renewed, contact: {$contact}");
        } elseif ($made !== 'own') {
            $this->line('  <fg=yellow>!</> security.txt was not renewed: '.OutputFormatter::escape($problem ?? "the server couldn't write it"));
            $this->line("    <fg=yellow>→</> Then: composer server security-txt --server={$server->name}".($problem === null ? '' : ' --contact=/PAGE').'  <fg=gray>(the site itself is fine)</>');
        }
    }

    /** The nightly job makes the sitemap; the first one is made right away. The site works, so a problem here only warns. */
    private function firstSitemap(Ssh $ssh, Server $server): void
    {
        if ((string) $server->setting('app.basic_auth', '') !== '') {
            return;   // nobody sees it without the password
        }
        try {
            $made = self::pairs((string) $this->remote($ssh, $server, SitemapCommand::firstScript($server), timeout: 900))['made'] ?? null;
        } catch (ProcessTimedOutException) {
            $made = 'it took over 15 minutes';
        }
        config([SitemapCommand::MADE => $made === 'yes']);
        if ($made !== null && $made !== 'yes') {
            $this->line('  <fg=yellow>!</> The sitemap could not be made: '.OutputFormatter::escape($made));
            $this->line("    <fg=yellow>→</> Then: composer server sitemap {$server->name}  <fg=gray>(makes it; the site itself is fine)</>");
        }
    }

    /** --commit-and-push (or its short form, --commit). */
    private function commitAndPush(): bool
    {
        return (bool) ($this->option('commit-and-push') || $this->option('commit'));
    }

    /** PHPStan, Pint and the tests (app.before_deploy): run here, before the server is touched. False = no deploy. */
    private function checks(Server $server, ?string $commit, bool $external, ?string $folder, ?GitRemote $repo = null): bool
    {
        $setting = $server->setting('app.before_deploy', 'auto');   // the project's composer.json has the last word
        $source = match (true) {
            $folder !== null => ['folder' => $folder],
            $external => ['commit' => $commit, 'repository' => (string) Source::of($server)->value, 'branch' => $server->branch],
            default => ['commit' => $commit],
        };
        $assets = $server->setting('app.assets');
        $standards = Standards::from(fn (string $key, mixed $default) => $server->setting($key, $default));
        // Where a missing package or phpstan.neon can be added: the code's folder on this computer, if any.
        $home = $folder ?? ($external ? null : Project::path());
        if (! $external && $folder === null && $standards->any()) {
            $this->offerHook(Project::path());
        }

        if ($this->pushedWithoutTests) {
            return true;   // said under Pushing
        }
        $this->newLine();
        $this->line('<options=bold>▸ Checking it here first</> ('.($folder !== null ? 'a copy of the folder' : 'a clean checkout of '.substr((string) $commit, 0, 7)).')');
        $level = $this->testing ?? 2;
        $project = Project::path();
        $timings = new CheckTimings;
        if ($level === 0) {
            $this->line('  <fg=yellow>!</> Testing skipped: nothing was checked.');

            return true;
        }
        // What the push just proved for this very commit is not proved again.
        $before = $commit !== null && ! $external ? $timings->passed($project, $commit) : null;
        if ($before !== null && $before['level'] >= $level && time() - $before['at'] < 86400) {
            $ago = max(1, (int) round((time() - $before['at']) / 60));
            $this->line('  <fg=green>✓</> checks already passed for '.substr((string) $commit, 0, 7)." ({$ago} min ago)");

            return true;
        }
        $began = microtime(true);
        try {
            $failure = (new PreDeployChecks($project))
                ->onProgress($this->checkProgress())
                ->skipCi((bool) $this->option('skip-ci'))
                ->skipTests($level === 1)
                ->run($source, $setting, is_array($assets) ? $assets : null, $this->checkStep(), $this->checkOutput(), $repo, $standards, $home);
        } catch (\RuntimeException $e) {
            $this->closeCheckLine();
            $this->components->error("Couldn't check the code, so nothing was deployed: {$e->getMessage()}");

            return false;
        }
        if ($failure === null) {
            $this->line('  <fg=green>✓</> passed');
            $timings->record($project, "testing:{$level}", (int) round(microtime(true) - $began));
            $commit !== null && ! $external && $timings->markPassed($project, $commit, $level);

            return true;
        }
        $this->reportFailure($failure, "nothing was deployed: {$server->name} is as it was", 'deploy', $home);

        return false;
    }

    /** False when another site has this domain. This app's own site under an old alias can be renamed right here. */
    private function siteIsFree(Ssh $ssh, Server $server): bool
    {
        $check = $ssh->script($server, Provision::siteCheck($server), 120);
        $check->run();
        $old = preg_match('/^oldname=([a-z0-9]+)$/m', $check->getOutput(), $m) === 1 ? $m[1] : null;
        $listed = (array) config('server-kit.servers', []);
        if ($old !== null && ! isset($listed[$old]) && $this->input->isInteractive() && ! $this->option('yes')) {
            $this->newLine();
            $this->line("<fg=yellow>!</> This site is called <options=bold>{$old}</> on the server and {$server->name} in .env.");

            return $this->call('server:rename', ['--old' => $old, '--new' => $server->name]) === self::SUCCESS;
        }

        return $this->remote($ssh, $server, Provision::siteCheck($server)) !== null;
    }

    /** .env and its copies must never get into git: add what .gitignore lacks, before anything is committed. */
    private function ignoreEnvCopies(Server $server): void
    {
        $added = GitIgnore::of($server)?->add();
        if ($added !== null && $added !== []) {
            $this->line('  <fg=yellow>!</> .gitignore let copies of .env, with its secrets, into git: added '.implode(', ', $added).'. Commit it.');
        }
    }

    /** No pre-push check in the project: say so and offer it. Never installed without a yes. */
    private function offerHook(string $project): void
    {
        $hook = new PrePushHook($project);
        if (! $hook->canRun() || $hook->state() !== PrePushHook::MISSING) {
            return;
        }
        $this->newLine();
        $this->line('<fg=yellow>!</> git push doesn\'t check your code yet. deploy still does.');
        if ($this->input->isInteractive() && ! $this->option('yes') && $this->yesNo('Also run PHPStan, Pint and the tests before every git push on this computer?')) {
            $problem = $hook->install();
            $problem === null ? $this->line('  <fg=green>✓</> installed: git push now checks first') : $this->components->warn($problem);
        } else {
            $this->line('  To turn it on later: composer server hooks install');
        }
    }

    /**
     * Build the front end for the commit the server's clone is at, in a clean
     * checkout on this computer, and put it in place there (app.assets). True
     * when done or when there's nothing to build.
     */
    private function assets(Ssh $ssh, Server $server, ?string $folder = null, bool $external = false): bool
    {
        $settings = $server->setting('app.assets');
        if (! is_array($settings)) {
            return true;   // switched off
        }
        if ($external) {
            $this->line('  <fg=green>✓</> <fg=gray>no front-end build: the source is another repository than this project (build it there, or use a folder source)</>');

            return true;
        }
        $project = $folder ?? Project::path();
        if (($why = AssetBuild::nothingToBuild($project)) !== null) {
            $this->line("  <fg=green>✓</> <fg=gray>no front-end build: {$why}</>");

            return true;
        }

        $info = $this->remote($ssh, $server, DeployScripts::buildInfo((string) $server->path, self::appUser($server)));
        if ($info === null) {
            return false;
        }
        $commit = self::pairs($info)['commit'] ?? '';
        $env = '';
        foreach (preg_split('/\R/', $info) as $line) {
            if (str_starts_with($line, 'env:')) {
                $env .= substr($line, 4)."\n";
            }
        }
        if ($commit === '' && $folder === null) {
            $this->components->error("Couldn't tell which commit {$server->path} on {$server->name} is at. Check the server answers: composer server health --server={$server->name}");

            return false;
        }

        $build = new AssetBuild($project, $settings);
        $this->line('    Building the front end here, for '.($folder !== null ? "the folder {$folder}" : substr($commit, 0, 7).' (what the server has)').':');
        $step = fn (string $step) => $this->line("    <fg=gray>…</> {$step}");
        try {
            $result = $folder !== null ? $build->buildFolder($folder, $env, $step) : ($build->canBuildHere($commit) ? $build->buildHere($commit, $env, $step) : $build->build($commit, $env, $step));
        } catch (\RuntimeException $e) {
            $this->components->error($e->getMessage());
            $this->line($e->getCode() === 127
                ? '  Node and npm are needed on this computer (the build runs here, not on the server). Install them with nvm: https://github.com/nvm-sh/nvm'
                : '  The commands are app.assets in config/server-kit.php (null switches the build off). To try the build the way deploy does: a clean copy of the commit, so a file that is not committed is missing there.');

            return false;
        }

        try {
            $size = round($result['bytes'] / 1048576, 1);
            $this->line("    <fg=gray>…</> uploading {$result['files']} files ({$size} MB)");

            return $this->remote($ssh, $server, DeployScripts::assets(
                (string) $server->path,
                Provision::appUser($server),
                $build->folder(),
                chunk_split(base64_encode((string) file_get_contents($result['archive'])), 76, "\n"),
                (int) ($settings['keep_days'] ?? 7),
            ), timeout: 600) !== null;
        } finally {
            @unlink($result['archive']);
        }
    }

    /**
     * Fetch the site from this computer and say what a visitor gets. When it has
     * no certificate yet, wait up to a minute for Caddy's first try, then say why
     * from Caddy's log. True when the site answers.
     */
    /**
     * Print results as check lines; the fix (if any) goes on the line under. Returns how many were failures.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $results
     */
    private function finalResults(array $results): int
    {
        $bad = 0;
        foreach ($results as [$level, $text, $fix]) {
            $this->line('  '.match ($level) {
                'ok' => '<fg=green>✓</>', 'warn' => '<fg=yellow>!</>', default => '<fg=red>✗</>'
            }." {$text}");
            if ($fix !== '') {
                $this->line("    {$fix}");
            }
            $bad += $level === 'bad' ? 1 : 0;
        }

        return $bad;
    }

    /** The checks after the site answered: the extra port, the certificate, where the domain points. Returns the failures. */
    private function finalExtras(Server $server, bool $siteOk): int
    {
        if ($server->url === null) {
            return 0;
        }
        $results = [];
        $host = Provision::siteHost($server);
        if ($siteOk && ! Provision::isPlain($server)) {
            $results[] = FinalChecks::certificateResult($server, FinalChecks::probe($host, Provision::sitePort($server)), Provision::sitePort($server), time());
        }
        if ($siteOk && ($port = FinalChecks::forwarderPort($server)) !== null) {
            try {
                $response = Http::timeout(10)->withoutRedirecting()->get("http://{$host}:{$port}/");
                $results[] = FinalChecks::forwarderResult($server, $port, $response->status(), (string) $response->header('Location'));
            } catch (\Throwable) {
                $results[] = FinalChecks::forwarderResult($server, $port, null, '');
            }
        }
        if (($dns = FinalChecks::dnsResult($server)) !== null) {
            $results[] = $dns;
        }

        return $this->finalResults($results);
    }

    private function siteState(Ssh $ssh, Server $server): bool
    {
        if ($server->url === null) {
            $this->line("  <fg=yellow>!</> <options=bold>The site</>: no domain, so nothing is served. Set one: composer server edit {$server->name} --url=example.com  (then deploy again)");

            return false;
        }

        $host = Provision::siteHost($server);
        $waited = 0;
        $again = 0;
        while (true) {
            try {
                $response = BasicAuth::apply(Http::timeout(15), $server)->withoutRedirecting()->get($server->url);
                $code = $response->status();
                // PHP-FPM and Caddy were just reloaded: give them a moment before calling it a failure.
                if (SiteCheck::worthAnotherTry($code) && $again < 5) {
                    $again++;
                    $again === 1 && $this->line("  <fg=gray>…</> answered {$code}: PHP may still be starting, asking again");
                    sleep(2);

                    continue;
                }
                $this->siteCode = $code;
                $ok = $code >= 200 && $code < 400;
                // A plain http site (port 80) that sends visitors to https: something else is doing it, and the site is not what was set up.
                $to = (string) $response->header('Location');
                if ($ok && $code >= 300 && str_starts_with((string) $server->url, 'http://') && str_starts_with(strtolower($to), 'https://')) {
                    $this->line("  <fg=red>✗</> <options=bold>{$server->url}</> answers {$code} and sends visitors to {$to}, even though this site is plain http.");
                    $this->redirectCauses($ssh, $server, $host);

                    return false;
                }
                $this->line('  '.($ok ? '<fg=green>✓</>' : '<fg=red>✗</>')." <options=bold>{$server->url}</> ".SiteCheck::status($code));

                return $ok;
            } catch (\Throwable $e) {
                [$certificate, $what] = SiteCheck::fetchError($e->getMessage(), $server->url);
            }

            // nginx's certificate is made while setup and deploy run (certbot), so there is nothing to wait for.
            if (! $certificate || Provision::webServer($server) === 'nginx') {
                $this->line("  <fg=red>✗</> <options=bold>{$server->url}</> {$what}".($certificate ? ': composer server health '.$server->name.'  (says why)' : ''));

                return false;
            }
            $log = $this->remote($ssh, $server, SiteCheck::caddyLog($host), quiet: true);
            $lines = array_map(fn (string $l) => substr($l, 6), preg_grep('/^caddy=/', preg_split('/\R/', (string) $log)));
            [$state, $why] = SiteCheck::certificate($lines);
            if ($state === 'failed' || $waited >= (Provision::dnsChallenge($server) !== null ? 180 : 60)) {
                $this->line("  <fg=red>✗</> <options=bold>{$server->url}</> doesn't work: {$what}.");
                $this->line('    '.($state === 'failed' ? $why : 'Caddy is still getting it: look again in a few minutes with composer server info'));
                if (Provision::dnsChallenge($server) === null && $this->reachWarning === null) {
                    foreach (Reach::behindFirewallHint($server->name) as $hint) {
                        $this->line('    '.$hint);
                    }
                }

                return false;
            }
            if ($waited === 0) {
                $this->line("  <fg=gray>…</> waiting for Caddy to get {$host}'s certificate");
            }
            sleep(5);
            $waited += 5;
        }
    }

    /** Look on the server for what sends a plain http site to https, and say what was found (else what it may be). */
    private function redirectCauses(Ssh $ssh, Server $server, string $host): void
    {
        $out = (string) $this->remote($ssh, $server, DeployScripts::redirectCause((string) $server->path, $host), quiet: true);
        $found = [];
        foreach (preg_grep('/^cause=/', preg_split('/\R/', $out) ?: []) as $line) {
            [$kind, $detail] = array_pad(explode('|', substr($line, 6), 2), 2, '');
            $found[] = match ($kind) {
                'app-url' => "the application: APP_URL in {$server->path}/.env is {$detail}. Change it to http://{$host}, then deploy again",
                'app-code' => 'the application forces https in its code: '.trim($detail).'. Remove it, or make it only for a site that has https; commit, push, deploy',
                'web' => "a web server file sends {$host} to https: {$detail}. On the server, remove that part (or the file), then: sudo systemctl reload caddy (or nginx)",
                default => null,
            };
        }
        $found = array_values(array_filter($found));
        if ($found !== []) {
            $this->line('  <fg=yellow>!</> Found:');
            foreach ($found as $i => $text) {
                $this->line('    '.($i + 1).') '.$text);
            }

            return;
        }
        $this->line('  <fg=yellow>!</> May be caused by:');
        $this->line('    1) the application forwarding (nothing found in its APP_URL or its code)');
        $this->line("    2) a left over Caddy or nginx file (none names {$host} with a redirect)");
        $this->line('    3) browser caching: Chrome remembers https for a site that used it (chrome://net-internals/#hsts, delete the domain)');
    }

    /** Say plainly whether the app's .env was made just now, and what went in it. */
    private function envSummary(Server $server, array $env): void
    {
        $file = "{$server->path}/.env";
        if (($env['env'] ?? '') === 'made') {
            $this->line("  <fg=green>✓</> <options=bold>.env</> created on {$server->name} for the first time, from {$env['env_from']}:");
            foreach ([$env['env_values'] ?? '', ...explode(';', $env['env_set'] ?? '')] as $item) {
                if (trim($item) !== '') {
                    $this->line('    - '.trim($item));
                }
            }
            $this->line("  Fill in the rest (mail, API keys, ...): composer server ssh {$server->name}  (then: sudo -u ".Provision::appUser($server)." nano {$file})");
        } elseif (($env['env'] ?? '') === 'kept') {
            $this->line("  <fg=green>✓</> <options=bold>.env</> was already there: left as it is ({$file}).");
        }
        $this->newLine();
    }

    /** The app folder and domain: asked the first time, kept in .env. */
    private function askOnce(Server $server): ?Server
    {
        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        $changed = false;

        // Where the code comes from: said once, in .env, so nobody has to guess.
        $inEnv = EnvFile::setServerValue($content, $server->name, 'SOURCE', '') !== null;   // a server made in config, not .env, has nowhere to keep the answer
        if ($inEnv && self::needsSource($server, $content)) {
            $source = $this->askSource($server);
            if ($source === null) {
                return null;
            }
            $content = EnvFile::setServerValue($content, $server->name, 'SOURCE', $source) ?? $content;
            $changed = true;
        }

        if ($server->app === 'laravel' && $server->url === null && ! EnvFile::hasServerValue($content, $server->name, 'URL')) {
            $url = trim((string) $this->ask("Site's domain, e.g. example.com (blank if none yet)", ''));
            if ($url !== '' && ! preg_match('#^https?://#', $url)) {
                $url = "https://{$url}";
            }
            $content = EnvFile::setServerValue($content, $server->name, 'URL', $url) ?? $content;
            $changed = true;
        }

        if (! $changed) {
            return $server;
        }
        if (@file_put_contents($env, $content) === false) {
            $this->components->warn("Couldn't write .env: the answers apply to this run only.");
        } else {
            $this->components->task('.env: saved', fn () => true);
        }
        self::loadServersFrom($content, (string) $server->setting('home', ''));

        return $this->reload($server);
    }

    private function reload(Server $server): Server
    {
        $env = EnvFile::pathFor($this->laravel, $server);
        if (is_readable($env)) {
            self::loadServersFrom((string) file_get_contents($env), (string) $server->setting('home', ''));
        }

        return (new ServerRepository((array) config('server-kit')))->find($server->name);
    }

    /**
     * server-kit is a dev package, so the server has no ServerList: a config file
     * calling it unguarded stops Laravel from loading there.
     */
    public static function configProblem(string $file): ?string
    {
        $text = is_file($file) ? (string) file_get_contents($file) : '';
        if (! preg_match('/^(?!.*class_exists).*ServerList::(fromEnv|addresses)\(/m', $text)) {
            return null;
        }

        return "config/server-kit.php calls ServerList without class_exists(), so Laravel can't load it on the server (server-kit isn't installed there). Change those lines to:\n"
            ."    'servers' => class_exists(ServerList::class) ? ServerList::fromEnv() : [],\n"
            ."    'admin' => class_exists(ServerList::class) ? ServerList::addresses(env('SERVER_KIT_SSH_FROM')) : [],\n"
            .'  then commit and push it, and deploy again.';
    }

    /** What goes where, before anything happens: the repository is this project's origin. */
    private function say(?GitRemote $repo, Server $server, ?string $commit, bool $external = false, ?string $folder = null): void
    {
        if ($folder !== null) {
            $this->newLine();
            $this->line("<options=bold>▸ Deploying the folder {$folder} to {$server->name}</>".($server->path !== null ? " ({$server->path})" : '').':');
            $this->line('  <fg=green>✓</> <fg=gray>The source is SERVER_KIT_n_SOURCE, a folder on this computer: its files are copied as they are now, git is not used.</>');
            $this->line('  <fg=green>✓</> <fg=gray>What its .gitignore lists, and the .env on the server, are left alone.</>');

            return;
        }

        $subject = '';
        if (! $external) {
            $log = new Process(['git', 'log', '-1', '--format=%s', $commit], Project::path());
            $log->run();
            $subject = mb_strimwidth(trim($log->getOutput()), 0, 60, '…');
        }

        $this->newLine();
        $this->line("<options=bold>▸ Deploying {$repo->host}/{$repo->path} to {$server->name}</>".($server->path !== null ? " ({$server->path})" : '').':');
        $this->line("  <fg=green>✓</> branch {$server->branch} as it is there: ".substr($commit, 0, 7).($subject !== '' ? " {$subject}" : ''));
        $this->line($external
            ? '  <fg=green>✓</> <fg=gray>The repository is SERVER_KIT_n_SOURCE; the server clones it from there, not from this computer.</>'
            : "  <fg=green>✓</> <fg=gray>The repository is this project's git remote 'origin'; the server clones it from there, not from this computer.</>");
    }

    private function repository(): ?GitRemote
    {
        $git = new Process(['git', 'config', '--get', 'remote.origin.url'], Project::path());   // as written, not rewritten by insteadOf
        $git->run();
        $repo = $git->isSuccessful() ? GitRemote::parse($git->getOutput()) : null;

        if ($repo === null) {
            $this->components->error("This project has no git remote 'origin'. The server gets the code from there: push the project to GitHub (or another git host) first.");
        }

        return $repo;
    }

    /**
     * On another branch than the one the server deploys: stop, switch to it, or make this branch the server's.
     * Returns the server (reloaded when its branch was changed), or null to stop. Without a terminal nothing is
     * offered: deploy then says what is wrong and the commands (branchOnOrigin).
     */
    private function branchMenu(Server $server): ?Server
    {
        $base = Project::path();
        $git = new Process(['git', 'branch', '--show-current'], $base);
        $git->run();
        $current = trim($git->getOutput());
        if ($current === '' || $current === $server->branch || $this->option('yes') || ! $this->input->isInteractive()) {
            return $server;
        }

        $choice = $this->pick("You're on {$current}, but {$server->name} deploys {$server->branch}:", [
            'stop' => 'Stop: change nothing',
            'switch' => "Switch to {$server->branch}, then continue",
            'set' => "Deploy {$current} to {$server->name} from now on (changes SERVER_KIT_n_BRANCH in .env)",
        ], 'stop');
        if ($choice === 'stop') {
            $this->line('  <fg=yellow>!</> Nothing was changed.');

            return null;
        }
        if ($choice === 'switch') {
            $switch = new Process(['git', 'switch', $server->branch], $base);
            $switch->run();
            if (! $switch->isSuccessful()) {
                $this->components->error("Couldn't switch to {$server->branch}: ".trim($switch->getErrorOutput()));
                $this->line("  Your changes on {$current} are in the way. Commit them there, or set them aside with: git stash. Then run this again.");

                return null;
            }
            $this->line("  <fg=green>✓</> switched to {$server->branch}");

            return $server;
        }

        if ($this->call('server:branch', ['branch' => $current, '--server' => $server->name]) !== self::SUCCESS) {
            return null;
        }

        return $this->reload($server);
    }

    /**
     * The server deploys one branch (SERVER_KIT_n_BRANCH, default main), and only
     * from the same branch here. Returns that branch's commit on origin.
     */
    private function branchOnOrigin(Server $server): ?string
    {
        $base = Project::path();
        $git = new Process(['git', 'branch', '--show-current'], $base);
        $git->run();
        $current = trim($git->getOutput());

        if ($current !== $server->branch) {
            $here = $current === '' ? "You're not on a branch" : "You're on {$current}";
            $this->components->error("{$here}, but {$server->name} deploys {$server->branch}.");
            $this->line("  Switch to it: git switch {$server->branch}");
            if ($current !== '') {
                $this->line("  Or deploy this branch to {$server->name}: composer server branch {$current} --server={$server->name}");
            }

            return null;
        }

        $remote = new Process(['git', 'ls-remote', '--heads', 'origin', "refs/heads/{$server->branch}"], $base);
        $remote->setTimeout(60);
        $remote->run();
        if (! $remote->isSuccessful()) {
            $this->components->error("Couldn't reach origin: ".trim($remote->getErrorOutput()));

            return null;
        }
        $commit = strtok(trim($remote->getOutput()), "\t");
        if ($commit === false) {
            $this->components->error("{$server->branch} isn't on origin yet: push it first (git push -u origin {$server->branch}).");

            return null;
        }

        return $commit;
    }

    /** What to check before this deploy: 0 nothing, 1 PHPStan and Pint, 2 and the tests. Null: not asked (the default, 2). */
    private ?int $testing = null;

    /** The push of this run went without a check: the same warning isn't said twice. */
    private bool $pushedWithoutTests = false;

    /** Asked once, first, before anything is pushed or checked: the push and the deploy both use the answer. */
    private function askTesting(Server $server): void
    {
        if ($server->app !== 'laravel') {
            return;
        }
        if ($this->option('skip-tests')) {
            $this->testing = 1;

            return;
        }
        if ($this->option('yes') || ! $this->input->isInteractive()) {
            return;
        }
        $timings = new CheckTimings;
        $project = Project::path();
        // From the time of each step the last runs took (PHPStan, Pint, the tests); nothing shown for a step never timed.
        $steps = [1 => [Standards::PINT, Standards::PHPSTAN], 2 => ['php artisan test']];
        $time = function (int $level) use ($timings, $project, $steps): string {
            $known = array_filter(array_map(fn (string $c) => $timings->estimate($project, $c), array_merge(...array_slice($steps, 0, $level))), fn ($t) => $t !== null);

            return $known === [] ? '' : ' ('.CheckTimings::short((int) array_sum($known)).')';
        };
        $choice = $this->pick('Testing', [
            'skip' => 'Skip',
            'light' => 'PHPStan and Pint only'.$time(1),
            'full' => 'PHPStan, Pint and Laravel Tests'.$time(2),
        ], 'full');
        $this->testing = ['skip' => 0, 'light' => 1, 'full' => 2][$choice];
    }

    /**
     * The server gets the branch as it is on origin. When this computer has more than that, a menu: look at it,
     * commit and push it, deploy as it is, or deploy without the tests. After a push the menu comes back, with what
     * is left, to pick how to deploy. Returns the commit to deploy (a new one after a push), null to stop.
     */
    private function deployMenu(string $commit, Server $server): ?string
    {
        $base = Project::path();
        $count = fn (int $n, string $what) => $n === 1 ? "1 {$what}" : "{$n} {$what}s";
        $measure = function () use ($base, &$commit): array {
            $ahead = new Process(['git', 'rev-list', '--count', 'HEAD', '--not', $commit], $base);
            $ahead->run();   // fails when origin has commits this copy hasn't fetched: nothing of ours is missing then
            $status = new Process(['git', 'status', '--porcelain'], $base);
            $status->run();

            return [$ahead->isSuccessful() ? (int) $ahead->getOutput() : 0, count(array_filter(preg_split('/\R/', $status->getOutput())))];
        };

        [$unpushed, $changed] = $measure();
        if ($unpushed === 0 && $changed === 0) {
            return $commit;   // nothing to choose: no menu
        }
        if ($this->option('yes') || ! $this->input->isInteractive()) {
            $what = implode(' and ', array_filter([$unpushed > 0 ? $count($unpushed, 'unpushed commit') : null, $changed > 0 ? $count($changed, 'uncommitted change') : null]));
            $this->newLine();
            $this->line("<fg=yellow>!</> {$what} will not be included. To include ".($unpushed + $changed > 1 ? 'them' : 'it').": composer server deploy {$server->name} --commit-and-push");

            return $commit;
        }

        while (true) {
            $parts = array_values(array_filter([$unpushed > 0 ? $count($unpushed, 'unpushed commit') : null, $changed > 0 ? $count($changed, 'uncommitted change') : null]));
            if ($parts === []) {
                return $commit;   // everything is on origin now: nothing left to choose
            }
            $them = count($parts) > 1 || $unpushed + $changed > 1 ? 'them' : 'it';
            $choice = $this->pick('Your changes', [
                'show' => 'Show me the '.implode(' and ', $parts),
                'push' => $changed > 0 ? (count($parts) > 1 ? 'Commit and push all of it' : 'Commit and push '.$parts[0]) : 'Push '.$parts[0],
                'deploy' => "Deploy without {$them}",
            ], 'push');   // what the server would miss is offered first
            if ($choice === 'show') {
                $this->showNotOnOrigin($commit, $base, $unpushed > 0, $changed > 0);

                continue;
            }
            if ($choice === 'push') {
                if (! $this->commitChanges($server->branch, agreed: true) || ($commit = $this->branchOnOrigin($server)) === null) {
                    return null;
                }
                [$unpushed, $changed] = $measure();   // what is left: the menu comes back to pick how to deploy

                continue;
            }

            return $commit;
        }
    }

    private function showNotOnOrigin(string $commit, string $base, bool $unpushed, bool $changed): void
    {
        $raw = fn (string $text) => $this->output->writeln($text, OutputInterface::OUTPUT_RAW);
        $git = function (array $args) use ($base): string {
            $p = new Process(['git', ...$args], $base);
            $p->run();

            return rtrim($p->getOutput());
        };
        $this->newLine();
        if ($unpushed) {
            $this->line('<options=bold>▸ Committed, not pushed yet</>');
            $raw($git(['log', '--stat', '--format=  %h %s', 'HEAD', '--not', $commit]));
        }
        if ($changed) {
            $this->line('<options=bold>▸ Not committed yet</>');
            $raw($git(['status', '--short']));
        }
        $there = 'cd '.Folder::path($base).' && ';
        $changed && $this->line("  <fg=gray>Line by line: {$there}git diff</>");
    }

    /** @return array<string, string>|null */
    private function probe(Ssh $ssh, Server $server): ?array
    {
        $out = $this->remote($ssh, $server, DeployScripts::probe((string) $server->path, self::appUser($server)));

        return $out === null ? null : self::pairs($out) + ['root' => 'no', 'has_caddy' => 'no', 'has_nginx' => 'no', 'has_php' => 'no', 'has_git' => 'no', 'folder' => 'missing', 'branch' => '', 'commit' => ''];
    }

    /** The URL the server can clone from: public over https, private with a read-only deploy key. */
    private function access(Ssh $ssh, Server $server, GitRemote $repo): ?string
    {
        if ($this->canRead($ssh, $server, $repo->httpsUrl())) {
            return $repo->httpsUrl();
        }
        if ($this->canRead($ssh, $server, $repo->sshUrl())) {
            return $repo->sshUrl();   // a key from an earlier run already works
        }

        $this->line("  <fg=red>✗</> {$server->name} can't read {$repo->name()}: the repository is private.");
        $this->explainDeployKey($server, $repo);
        if (! $this->option('yes') && ! $this->input->isInteractive()) {   // -n is not a yes
            $this->line("  Nobody to ask, so no key was made. To give {$server->name} read-only access: composer server deploy {$server->name} --yes");

            return null;
        }
        if (! $this->option('yes') && ! $this->yesNo("Give {$server->name} read-only access to it?")) {
            return null;
        }

        $out = $this->remote($ssh, $server, DeployScripts::asUser(self::appUser($server), DeployScripts::deployKey($repo, "server-kit {$server->name}")));
        $key = self::pairs((string) $out)['pubkey'] ?? '';
        if ($key === '') {
            return null;
        }

        if ($this->addWithGh($repo, $server, $key)) {
            $this->line('  <fg=green>✓</> added to GitHub as a read-only deploy key');
        }

        for ($try = 1; ! $this->canRead($ssh, $server, $repo->sshUrl()); $try++) {
            if ($try > 3) {
                $this->components->error("{$server->name} still can't read {$repo->name()}. Check the key was added to that repository, then run deploy again.");

                return null;
            }
            $this->newLine();
            $where = $repo->keysPage() ?? "{$repo->host}: the repository's deploy keys";
            $this->line("Add this key to {$repo->name()} (read-only: leave write access off):");
            $this->line("  {$where}");
            $this->newLine();
            $this->line("  {$key}");
            $this->newLine();
            $this->ask("Press Enter once it's added", '');
        }
        $this->line("  <fg=green>✓</> {$server->name} can read the repository");

        return $repo->sshUrl();
    }

    /** How read-only access works, and how to set it up by hand. */
    private function explainDeployKey(Server $server, GitRemote $repo): void
    {
        $user = self::appUser($server) ?? (string) ($server->user ?? 'the login user');
        $file = "~{$user}/.ssh/{$repo->keyFile()}";
        $page = $repo->keysPage() ?? "{$repo->host}: the repository's deploy keys";

        $this->line("  Deploy makes an SSH key for {$user} on {$server->name} ({$file}) and adds it to the repository's deploy");
        $this->line('  keys, read-only: it can read this one repository and nothing else. Delete it there to take access away.');
        $this->line("  <fg=gray>By hand: on the server, sudo -u {$user} ssh-keygen -t ed25519 -N '' -f {$file}; add the .pub file at</>");
        $this->line("  <fg=gray>{$page} (write access off), then deploy again.</>");
    }

    private function canRead(Ssh $ssh, Server $server, string $url): bool
    {
        return (self::pairs((string) $this->remote($ssh, $server, DeployScripts::asUser(self::appUser($server), DeployScripts::canRead($url)), quiet: true))['read'] ?? '') === 'yes';
    }

    /** @return array<string, string> what a new .env gets besides APP_KEY */
    private static function envValues(Server $server): array
    {
        $url = (string) $server->url;

        return array_filter([
            'APP_ENV' => (string) ($server->setting('app.expect_env') ?: 'production'),
            'APP_DEBUG' => 'false',
            'APP_URL' => $url,
            'SESSION_SECURE_COOKIE' => str_starts_with($url, 'https://') ? 'true' : '',
            'DB_CONNECTION' => Database::connection($server) ?? '',   // its type's database service; none: the app's own (SQLite)
            ...AppEnvironment::required($server),   // what the app-env check expects
        ], fn ($v) => $v !== '');
    }

    /** Laravel apps and Python projects are cloned, owned and run by their own user (no sudo); others by the login user. */
    private static function appUser(Server $server): ?string
    {
        return match ($server->app) {
            'laravel' => Provision::appUser($server),
            'python' => PythonDeploy::user($server),
            default => null,
        };
    }

    /** Is the git source this project's own remote 'origin' (written out in .env)? Then it deploys like the default. */
    private function isThisProject(Source $source): bool
    {
        $git = new Process(['git', 'config', '--get', 'remote.origin.url'], Project::path());
        $git->run();
        $origin = $git->isSuccessful() ? GitRemote::parse($git->getOutput()) : null;

        return $origin !== null && $source->remote() !== null && $origin->name() === $source->remote()->name();
    }

    /** The source folder, when it is there and rsync is here; otherwise say what to do (null). */
    private function sourceFolder(Source $source): ?string
    {
        $folder = $source->folder(Project::path());
        if ($folder === null || ! is_dir($folder)) {
            $this->components->error("The source folder {$source->value} isn't there ({$folder}). Fix SERVER_KIT_n_SOURCE in .env, or use a git address.");

            return null;
        }
        $rsync = new Process(['rsync', '--version']);
        try {
            $rsync->run();
        } catch (\Throwable) {
        }
        if (! $rsync->isSuccessful()) {
            $this->components->error('rsync is needed here to copy the folder: sudo apt install rsync');

            return null;
        }

        return $folder;
    }

    /** Copy the folder to the server as the app user. */
    private function upload(Ssh $ssh, Server $server, string $folder): bool
    {
        $app = self::appUser($server);
        $path = $server->app === 'python' ? PythonDeploy::path($server) : (string) $server->path;
        if ($this->remote($ssh, $server, DeployScripts::ensureRsync()) === null
            || ($server->app === 'laravel' && $this->remote($ssh, $server, DeployScripts::folder($path, $app)) === null)) {
            return false;
        }

        $process = new Process(Upload::command($ssh, $server, $folder, $path, $app));
        $process->setTimeout(1800);
        $process->run();
        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput()) ?: trim($process->getOutput());
            $this->components->error("Copying {$folder} to {$server->destination()} failed: ".implode(' | ', array_slice(array_filter(array_map('trim', explode("\n", $error))), -3)));

            return false;
        }
        $this->line('  <fg=green>✓</> '.Upload::transferred($process->getOutput()).' files copied');

        return true;
    }

    /** The tip of the server's branch in a repository, read from here (no local clone of it needed). */
    private function commitOn(string $url, Server $server): ?string
    {
        $remote = new Process(['git', 'ls-remote', '--heads', $url, "refs/heads/{$server->branch}"]);
        $remote->setTimeout(60);
        $remote->run();
        if (! $remote->isSuccessful()) {
            $this->components->error("Couldn't read {$url} from this computer: ".trim($remote->getErrorOutput()));
            $this->line('  Deploy asks the repository which commit the branch is at. Log in to git here (an SSH key or the GitHub CLI), or use an https address.');

            return null;
        }
        $commit = strtok(trim($remote->getOutput()), "\t");
        if ($commit === false) {
            $this->components->error("{$server->branch} isn't in that repository.");

            return null;
        }

        return $commit;
    }

    /**
     * A Python project, with its code on the server: virtualenv and requirements, .env, then its systemd
     * units (its own systemd folder, or ones made from SERVER_KIT_n_COMMAND and SERVER_KIT_n_RUN_EVERY).
     */
    private function installPython(Ssh $ssh, Server $server, ?string $commit, ?string $folder = null): int
    {
        $this->newLine();
        $this->line('<options=bold>▸ Installing it</>');
        $out = $this->remote($ssh, $server, DeployScripts::asUser(self::appUser($server), PythonDeploy::install($server)), timeout: 1800);
        if ($out === null) {
            return self::FAILURE;
        }
        $env = self::pairs($out)['env'] ?? 'none';

        $this->newLine();
        $this->line('<options=bold>▸ Starting it (systemd)</>');
        if ($this->remote($ssh, $server, PythonDeploy::units($server), timeout: 300) === null) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->line('  <fg=green>✓</> Deployed '.($commit !== null ? substr($commit, 0, 7) : 'the folder')." to {$server->name} in ".PythonDeploy::path($server).'.');
        if ($env === 'made') {
            $this->line('  <fg=green>✓</> <options=bold>.env</> was made from .env.example. Fill in its secrets (saving restarts its programs):');
            $this->line("    composer server env {$server->name}");
        }

        // Final checks: its programs are running, the clock is right, its page answers.
        $this->newLine();
        $this->line('<options=bold>▸ Final checks</>');
        $problems = $this->finalResults(FinalChecks::piResults((string) $this->remote($ssh, $server, FinalChecks::pi($server), quiet: true), $server));
        if (($page = FinalChecks::pageUrl($server)) !== null) {
            $code = null;
            $start = microtime(true);
            try {
                $code = Http::timeout(10)->withoutRedirecting()->get($page)->status();
            } catch (\Throwable) {
            }
            $problems += $this->finalResults([FinalChecks::pageResult($server, $page, $code, (int) round((microtime(true) - $start) * 1000))]);
        }
        $this->line("  Check it any time: composer server health --server={$server->name}");

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** With the GitHub CLI logged in, add the key for them. */
    private function addWithGh(GitRemote $repo, Server $server, string $key): bool
    {
        if (! $repo->isGitHub()) {
            return false;
        }
        $auth = new Process(['gh', 'auth', 'status']);
        try {
            $auth->run();
        } catch (\Throwable) {
            return false;
        }
        if (! $auth->isSuccessful()) {
            return false;
        }

        $add = new Process(['gh', 'repo', 'deploy-key', 'add', '-', '--repo', $repo->path, '--title', "server-kit: {$server->name}"]);
        $add->setInput($key."\n");
        $add->run();

        return $add->isSuccessful();
    }
}
