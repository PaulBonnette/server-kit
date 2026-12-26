<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Links\SitemapSetup;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Give a site a sitemap that stays up to date, one step at a time: first add spatie/laravel-sitemap and its nightly
 * job to the project (asks first), then, once that is deployed, make the sitemap on the server right away.
 */
class SitemapCommand extends Command
{
    use FirstServer;
    use InItsProject;
    use OffersExcuse;
    use PicksFromLists;
    use RemoteSteps;
    use Targets;

    /** Set by a deploy that made the first sitemap, so it isn't made twice. */
    public const MADE = 'server-kit.sitemap_made';

    protected $signature = 'server:sitemap
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--yes : Don\'t ask}';

    protected $description = 'Add a sitemap that is made every night, and make it now';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'sitemap')) {
            return self::FAILURE;
        }
        if ($server->app !== 'laravel' || $server->url === null) {
            $this->components->error($server->app !== 'laravel'
                ? "{$server->name} is a {$server->type} server: a sitemap is for a Laravel site."
                : "{$server->name} has no domain, so there is no site to list. Give it one: composer server edit {$server->name} --url=example.com");

            return self::FAILURE;
        }
        if (($elsewhere = $this->inItsProject($server)) !== null) {
            return $elsewhere;
        }

        $setup = new SitemapSetup(Project::path());

        if ($setup->missing() !== []) {
            return $this->add($setup, $server, $ssh);
        }
        // Added here, but not on the server yet: a deploy comes first.
        if ($this->asks() && (self::pairs((string) $this->remote($ssh, $server, self::hasScript($server), quiet: true))['has'] ?? '') === 'no') {
            $this->newLine();
            $this->line("  This project makes its sitemap with php artisan sitemap:generate, but {$server->name} doesn't have that yet.");

            return $this->deployAndMake($server, $ssh);
        }

        return $this->make($ssh, $server);
    }

    private function asks(): bool
    {
        return ! $this->option('yes') && $this->input->isInteractive();
    }

    /** The server makes the sitemap, so what was added must be on it first. */
    private function deployAndMake(Server $server, Ssh $ssh): int
    {
        $deploy = "composer server deploy {$server->name} --commit-and-push";
        if (! $this->asks() || ! $this->confirm('Deploy it and make the first sitemap now? (deploy shows what it will commit, and asks first)', true)) {
            $this->newLine();
            $this->line('Next:');
            $this->line("  <fg=cyan>{$deploy}</>  <fg=gray>(shows what changed, commits and pushes it, puts it on the server, and makes the first sitemap)</>");

            return self::SUCCESS;
        }
        config([self::MADE => false]);
        if ($this->call('server:deploy', ['server-name' => $server->name, '--commit-and-push' => true]) !== self::SUCCESS) {
            if (! config(self::MADE)) {
                $this->newLine();
                $this->line("  <fg=yellow>!</> No sitemap yet: see above why deploy stopped. The next deploy that works makes it: <fg=cyan>{$deploy}</>");
            }

            return self::FAILURE;
        }

        return config(self::MADE) ? self::SUCCESS : $this->make($ssh, $server);
    }

    /** Step 1: the project on this computer. */
    private function add(SitemapSetup $setup, Server $server, Ssh $ssh): int
    {
        $this->newLine();
        $this->line('<options=bold>A sitemap for '.Provision::siteHost($server).', made every night</>: this changes the project on this computer:');
        $this->newLine();
        foreach ($setup->missing() as $step) {
            $this->line("  • {$step}");
        }
        if (self::hasRoute()) {
            $this->newLine();
            $this->line('  <fg=yellow>!</> This project makes /sitemap.xml itself, with a route. The new file is served instead of it, and lists only');
            $this->line('    pages that something links to. Take the route out, or keep yours and excuse the error.');
        }
        $this->newLine();
        if (! $this->option('yes') && ! $this->input->isInteractive()) {
            $this->components->error("Nothing was changed: there is no terminal to ask in. To add it without being asked: composer server sitemap {$server->name} --yes");

            return self::FAILURE;
        }
        $do = $this->pick("Sitemap for {$server->name}", ['leave' => 'Leave as is', 'add' => 'Add it', 'excuse' => 'Excuse the error'], 'add');
        if ($do === 'excuse') {
            return $this->excuse($server, 'sitemap-job');
        }
        if ($do === 'leave') {
            $this->line('  Nothing was changed.');

            return self::FAILURE;
        }

        // The package first: without it the command would break the app's artisan.
        if (! $setup->hasPackage() && ! $this->requirePackage()) {
            $this->components->error('Composer couldn\'t add '.SitemapSetup::PACKAGE.', so nothing else was changed. What it says above is why.');

            return self::FAILURE;
        }
        if (($file = $setup->write((string) $server->url)) !== null) {
            $this->components->error("Couldn't write {$file}. Check who owns it: ls -l ".Project::path()."/{$file}");

            return self::FAILURE;
        }
        $this->line('  <fg=green>✓</> added: '.SitemapSetup::PACKAGE.', and php artisan sitemap:generate every night at 03:00');
        if (self::tracked()) {
            $this->line('  <fg=yellow>!</> public/sitemap.xml is in git, and the server\'s own would clash with it. Take it out: git rm --cached public/sitemap.xml');
        }
        $this->newLine();

        return $this->deployAndMake($server, $ssh);
    }

    /** Step 2: on the server, as the app user, the same as the nightly job. */
    private function make(Ssh $ssh, Server $server): int
    {
        $this->newLine();
        $this->line('Making the sitemap of '.Provision::siteHost($server).' (it visits every page, so this can take a few minutes)');
        if ($this->remote($ssh, $server, self::script($server), timeout: 900) === null) {
            return self::FAILURE;
        }
        $this->line("  Check it: composer server health {$server->name} --check=sitemap-job,sitemap");

        return self::SUCCESS;
    }

    /** Whether the server has the command: has=yes or has=no. Nothing when no app is there. */
    private static function hasScript(Server $server): string
    {
        $path = escapeshellarg((string) $server->path);

        return DeployScripts::asUser(Provision::appUser($server), <<<SH
        d={$path}; [ -d "\$d/current" ] && d="\$d/current"
        cd "\$d" 2>/dev/null || exit 0
        grep -rqs 'sitemap:generate' app routes && echo has=yes || echo has=no
        SH);
    }

    /** At the end of a deploy: the first sitemap, when the app has the command and no sitemap was ever made. Never an error: the site works. */
    public static function firstScript(Server $server): string
    {
        $path = escapeshellarg((string) $server->path);

        return DeployScripts::asUser(Provision::appUser($server), <<<SH
        d={$path}; [ -d "\$d/current" ] && d="\$d/current"
        cd "\$d" 2>/dev/null || exit 0
        [ ! -s public/sitemap.xml ] && grep -rqs 'sitemap:generate' app routes || exit 0
        php artisan list --raw 2>/dev/null | grep -q '^sitemap:generate' || exit 0
        echo "step=no sitemap yet, so it is made now (it visits every page: this can take a few minutes)"
        umask 007
        if out=\$(php artisan sitemap:generate --no-ansi 2>&1); then echo "step=\$(printf '%s' "\$out" | grep -v '^[[:space:]]*\$' | tail -1 | sed 's/^[[:space:]]*//')"; echo made=yes
        else echo "made=\$(printf '%s' "\$out" | grep -v '^[[:space:]]*\$' | tail -1 | sed 's/^[[:space:]]*//')"; fi
        SH);
    }

    public static function script(Server $server): string
    {
        $path = escapeshellarg((string) $server->path);

        return DeployScripts::asUser(Provision::appUser($server), <<<SH
        d={$path}; [ -d "\$d/current" ] && d="\$d/current"
        cd "\$d" 2>/dev/null || { echo "error=nothing is deployed yet. Run: composer server deploy {$server->name}"; exit 1; }
        if ! php artisan list --raw 2>/dev/null | grep -q '^sitemap:generate'; then
          echo "error=the server doesn't have the sitemap command yet. Commit your changes, then run: composer server deploy {$server->name}"; exit 1
        fi
        umask 007
        if out=\$(php artisan sitemap:generate --no-ansi 2>&1); then echo "step=\$(printf '%s' "\$out" | grep -v '^[[:space:]]*\$' | tail -1 | sed 's/^[[:space:]]*//')"
        else echo "error=the sitemap could not be made: \$(printf '%s' "\$out" | grep -v '^[[:space:]]*\$' | tail -1 | sed 's/^[[:space:]]*//')"; exit 1; fi
        SH);
    }

    private function requirePackage(): bool
    {
        $composer = getenv('COMPOSER_BINARY') ?: (new ExecutableFinder)->find('composer', 'composer');
        $process = new Process([$composer, 'require', SitemapSetup::PACKAGE.':'.SitemapSetup::VERSION, '--no-interaction'], Project::path(), timeout: 600);
        $process->run(fn (string $type, string $text) => $this->output->write($text, false, OutputInterface::OUTPUT_RAW));

        return $process->isSuccessful();
    }

    private static function hasRoute(): bool
    {
        return collect(Route::getRoutes()->getRoutes())->contains(fn ($route) => trim($route->uri(), '/') === 'sitemap.xml');
    }

    private static function tracked(): bool
    {
        $git = new Process(['git', 'ls-files', '--error-unmatch', 'public/sitemap.xml'], Project::path());
        $git->run();

        return $git->isSuccessful();
    }
}
