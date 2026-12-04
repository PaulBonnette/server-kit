<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\GitRemote;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;

/**
 * Put this project on a server. The first time, it asks for what's missing
 * (app folder, domain), offers to set the server up, and gets the server
 * read access to the repository (a read-only deploy key) before cloning.
 *
 * Installing the app (composer, .env, database, assets, web server) is next.
 */
class DeployCommand extends Command
{
    use FirstServer;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:deploy
        {server-name? : Shortcut for --server}
        {--server= : Server name}';

    protected $description = 'Put this project on a server (first time: folder, setup, repository access, clone)';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->pickServer($servers);
        if ($server === null) {
            return self::FAILURE;
        }

        // 1. What the server needs to know, asked once and kept in .env.
        $server = $this->askOnce($server);

        // 2. The code comes from the repository, not from this computer.
        $repo = $this->repository();
        if ($repo === null || ! $this->localChangesOk()) {
            return self::FAILURE;
        }

        // 3. Is the server set up?
        $probe = $this->probe($ssh, $server);
        if ($probe === null) {
            return self::FAILURE;
        }
        $missing = $server->role === 'laravel'
            ? in_array('no', [$probe['has_nginx'], $probe['has_php'], $probe['has_git']], true)
            : $probe['has_git'] === 'no';
        if ($probe['root'] === 'yes' || $missing) {
            $this->newLine();
            $this->line("<options=bold>{$server->name}</> isn't set up yet".($probe['root'] === 'yes' ? ' (logged in as root)' : '').'.');
            if (! $this->confirm('Set it up now?', true)) {
                return self::FAILURE;
            }
            if ($this->call('server:setup', ['--server' => $server->name]) !== self::SUCCESS) {
                return self::FAILURE;
            }
            $server = $this->reload($server->name);
            $probe = $this->probe($ssh, $server);
            if ($probe === null) {
                return self::FAILURE;
            }
        }

        // 4. Get the code onto the server.
        $this->newLine();
        $this->line("Getting the code onto <options=bold>{$server->name}</>…");

        if ($probe['folder'] === 'clone') {
            $this->line("  <fg=green>✓</> already there ({$server->path})");
        } elseif ($probe['folder'] === 'other') {
            $this->components->error("{$server->path} on {$server->name} has files in it but isn't a git clone. Empty it, or pick another folder (SERVER_KIT_n_PATH in .env).");

            return self::FAILURE;
        } else {
            $url = $this->access($ssh, $server, $repo);
            if ($url === null) {
                return self::FAILURE;
            }
            if ($this->remote($ssh, $server, DeployScripts::folder((string) $server->path)) === null
                || $this->remote($ssh, $server, DeployScripts::cloneInto($url, (string) $server->path), timeout: 600) === null) {
                return self::FAILURE;
            }
        }

        $this->newLine();
        $this->components->info("The code is on {$server->name} in {$server->path}.");
        $this->line('Installing it (composer, .env, database, assets, web server) is the next part of deploy: not built yet.');

        return self::SUCCESS;
    }

    private function pickServer(ServerRepository $servers): ?Server
    {
        $target = $this->target('server-name');
        $all = $servers->all();
        if ($target === null) {
            if ($all === []) {
                $this->components->error('No servers yet: add SERVER_KIT_1_HOST to .env (or run this in a terminal to be asked).');

                return null;
            }
            $target = count($all) === 1 ? array_key_first($all) : $this->choice('Which server?', array_keys($all));
        }

        return $servers->find((string) $target);
    }

    /** The app folder and domain: asked the first time, kept in .env. */
    private function askOnce(Server $server): Server
    {
        $env = $this->laravel->basePath('.env');
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        $changed = false;

        if ($server->path === null) {
            $default = '/var/www/'.(preg_replace('/[^a-z0-9.-]+/', '-', strtolower(basename($this->laravel->basePath()))) ?: 'app');
            $path = '';
            while (! str_starts_with($path, '/')) {
                $path = rtrim(trim((string) $this->ask("Where should the app live on {$server->name}?", $default)), '/');
            }
            $content = EnvFile::setServerValue($content, $server->name, 'PATH', $path) ?? $content;
            $changed = true;
        }

        if ($server->url === null && ! EnvFile::hasServerValue($content, $server->name, 'URL')) {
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
        self::loadServersFrom($content);

        return $this->reload($server->name);
    }

    private function reload(string $name): Server
    {
        $env = $this->laravel->basePath('.env');
        if (is_readable($env)) {
            self::loadServersFrom((string) file_get_contents($env));
        }

        return (new ServerRepository((array) config('server-kit')))->find($name);
    }

    private function repository(): ?GitRemote
    {
        $git = new Process(['git', 'remote', 'get-url', 'origin'], $this->laravel->basePath());
        $git->run();
        $repo = $git->isSuccessful() ? GitRemote::parse($git->getOutput()) : null;

        if ($repo === null) {
            $this->components->error("This project has no git remote 'origin'. The server gets the code from there: push the project to GitHub (or another git host) first.");
        }

        return $repo;
    }

    /** The server gets what's in the repository: say what isn't there yet. */
    private function localChangesOk(): bool
    {
        $status = new Process(['git', 'status', '--porcelain', '--branch'], $this->laravel->basePath());
        $status->run();
        $lines = array_values(array_filter(preg_split('/\R/', $status->getOutput())));

        $count = fn (int $n, string $what) => $n === 1 ? "1 {$what}" : "{$n} {$what}s";
        $notThere = [];
        $neverPushed = false;
        if (preg_match('/\[ahead (\d+)/', $lines[0] ?? '', $m)) {
            $notThere[] = $count((int) $m[1], 'unpushed commit');
        } elseif (isset($lines[0]) && ! str_contains($lines[0], '...')) {
            $neverPushed = true;
        }
        if (count($lines) > 1) {
            $notThere[] = $count(count($lines) - 1, 'uncommitted change');
        }
        if ($notThere === [] && ! $neverPushed) {
            return true;
        }

        $this->newLine();
        if ($neverPushed) {
            $this->line('<fg=yellow>!</> This branch has never been pushed: it will not be included.');
        }
        if ($notThere !== []) {
            $this->line('<fg=yellow>!</> '.implode(' and ', $notThere).' will not be included.'.(count($lines) > 1 ? " ('git diff' to list)" : ''));
        }

        return $this->confirm('Deploy anyway?', true);
    }

    /** @return array<string, string>|null */
    private function probe(Ssh $ssh, Server $server): ?array
    {
        $out = $this->remote($ssh, $server, DeployScripts::probe((string) $server->path));

        return $out === null ? null : self::pairs($out) + ['root' => 'no', 'has_nginx' => 'no', 'has_php' => 'no', 'has_git' => 'no', 'folder' => 'missing'];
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
        if (! $this->confirm("Give {$server->name} read-only access to it?", true)) {
            return null;
        }

        $out = $this->remote($ssh, $server, DeployScripts::deployKey($repo, "server-kit {$server->name}"));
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

    private function canRead(Ssh $ssh, Server $server, string $url): bool
    {
        return (self::pairs((string) $this->remote($ssh, $server, DeployScripts::canRead($url), quiet: true))['read'] ?? '') === 'yes';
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
