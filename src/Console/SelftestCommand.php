<?php

namespace PaulBonnette\ServerKit\Console;

use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

/**
 * server-kit's release test, on a real, brand-new server: what a developer
 * would run, start to finish, with each result checked. Health on the new
 * server, user, setup, health and health --list, setup again (nothing may
 * change), deploy (this project, twice), a reboot, health once more and the
 * health --security. Run it from any project: its types, database and front end are tested.
 *
 *   composer server selftest            asks which server
 *   composer server selftest --resume   carries on after setup, after a failure
 *
 * It changes the server for good, so it refuses, before it changes anything:
 *   - a server tagged production, or called production or prod;
 *   - a server that isn't new: root can't log in with your key, the admin user
 *     is there, server-kit has set it up, or an app or its .env is there.
 * Then you type the server's name. It keeps its own .env and known_hosts, and
 * gives the server no domain (never your live one) and no scheduler or queue
 * workers (the app's jobs don't run there). At the end it writes the server's
 * new login user back to your .env and the server's new host key to your
 * known_hosts, and removes the deploy key from GitHub.
 */
class SelftestCommand extends Command
{
    use Targets;

    protected $signature = 'server:selftest
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--resume : Carry on after setup, on the server an earlier selftest set up (it stopped with a failure)}';

    protected $description = 'Test server-kit on a brand-new server, start to finish (never on production)';

    /** On the server: set by a selftest, so --resume only carries on there. */
    public const MARKER = '/etc/server-kit/selftest';

    /** After setup, before a deploy and without a domain, the checks that may be other than ok, and what they may be. */
    public const EXPECTED_AFTER_SETUP = [
        'firewall' => ['ok', 'warn'],   // warn: SSH from one address only, a lockout risk
        'access' => ['ok', 'warn'],     // warn: one key only
        'app-env' => ['fail'],          // no app deployed yet
        'public-files' => ['skip'],     // no public/ before a deploy
        'deployed' => ['skip'],         // nothing deployed yet
        'storage' => ['skip'],          // nothing deployed yet
        'http' => ['warn'],             // no domain
        'exposed' => ['skip'],
        'sitemap' => ['skip'],
        'not-found' => ['skip'],
    ];

    /** After a deploy (no domain): the app's .env is there, so app-env passes too. */
    public const EXPECTED_AFTER_DEPLOY = [
        'firewall' => ['ok', 'warn'],
        'access' => ['ok', 'warn'],
        'http' => ['warn'],
        'exposed' => ['skip'],
        'sitemap' => ['skip'],
        'not-found' => ['skip'],
    ];

    private string $dir;

    private string $alias;

    private string $host;

    private string $admin;

    /** Your known_hosts: the selftest uses its own, and gives yours the new key at the end. */
    private string $knownHosts = '';

    public function handle(ServerRepository $servers): int
    {
        try {
            return $this->selftest($servers);
        } finally {
            // Stopped before it made anything (refused, or not confirmed): leave no folder behind.
            if (isset($this->dir) && is_dir($this->dir) && ! is_file("{$this->dir}/.env")) {
                (new Process(['rm', '-rf', $this->dir]))->run();
            }
        }
    }

    private function selftest(ServerRepository $servers): int
    {
        $server = $this->pick($servers);
        if ($server === null || $this->unsupported($server, 'selftest')) {
            return self::FAILURE;
        }
        $this->alias = $server->name;
        $this->host = $server->host;
        $this->admin = (string) $server->setting('security.user', 'admin');
        $this->dir = sys_get_temp_dir().'/server-kit-selftest-'.substr(sha1($server->host), 0, 10);
        $resume = (bool) $this->option('resume');
        $project = $this->laravel->basePath();
        // The app's jobs never run on a test server: no scheduler, no queue workers.
        config(['server-kit.app.scheduler' => false, 'server-kit.app.queue_workers' => 0]);

        if ($resume && ! is_file("{$this->dir}/.env")) {
            $this->components->error("Nothing to resume: no earlier selftest of {$server->name} stopped with a failure. Run it without --resume.");

            return self::FAILURE;
        }
        if (! $resume) {
            (new Process(['rm', '-rf', $this->dir]))->run();
            @mkdir($this->dir, 0700, true);
            file_put_contents("{$this->dir}/known_hosts", '');
        }
        $this->knownHosts = (string) (config('server-kit.ssh.options.UserKnownHostsFile')
            ?: (getenv('HOME') ?: ($_SERVER['HOME'] ?? '')).'/.ssh/known_hosts');
        config(['server-kit.ssh.options.UserKnownHostsFile' => "{$this->dir}/known_hosts"]);

        // 1. New, or (--resume) the one this test set up. Only reads; nothing changes yet.
        $problems = $resume ? $this->notOurs($server) : $this->notNew($server);
        if ($problems !== []) {
            $this->components->error("{$server->name} isn't ".($resume ? 'the server an earlier selftest set up' : 'a brand-new server').': nothing was changed.');
            foreach ($problems as $problem) {
                $this->line("  <fg=red>✗</> {$problem}");
            }
            if (! $resume) {
                $this->line('  <fg=gray>The selftest changes a server for good: give it a new one (rebuild it, or make another).</>');
            }

            return self::FAILURE;
        }
        $this->line("  <fg=green>✓</> {$server->name} is ".($resume ? 'the server an earlier selftest set up' : 'brand-new: root logs in, nothing of server-kit or an app on it'));

        // The project it deploys: from its repository, so it needs one.
        $origin = new Process(['git', 'config', '--get', 'remote.origin.url'], $project);
        $origin->run();
        $repo = trim($origin->getOutput());
        if ($repo === '') {
            $this->components->error('The selftest deploys this project, from its git repository: it has no origin. Run it from a project on GitHub (or another git host).');

            return self::FAILURE;
        }

        // 2. You say so, by name.
        if (! $this->input->isInteractive()) {
            $this->components->error('The selftest asks you to type the server\'s name: run it in a terminal.');

            return self::FAILURE;
        }
        $this->newLine();
        $this->line("  The selftest sets up {$server->name} ({$server->host}) as a {$server->type} server, deploys this project to it");
        $this->line("  ({$server->branch} from {$repo}, without the scheduler or queue workers, so none of the app's jobs run there),");
        $this->line('  reboots it, and leaves it set up. A private repository gets a read-only deploy key, removed again at the end.');
        if (trim((string) $this->ask("Type {$server->name} to go on")) !== $server->name) {
            $this->components->warn('Not the name: nothing was changed.');

            return self::FAILURE;
        }

        // 3. In a project folder of its own: its .env, your settings, your SSH_FROM and ntfy topic.
        $envPath = $this->laravel->environmentPath();
        $mine = self::readEnv(EnvFile::path($this->laravel));
        if (! $resume) {
            file_put_contents("{$this->dir}/.env", implode("\n", [
                'SERVER_KIT_SSH_FROM='.($mine['SERVER_KIT_SSH_FROM'] ?? ''),
                ...(isset($mine['SERVER_KIT_NTFY_TOPIC']) ? ['SERVER_KIT_NTFY_TOPIC='.$mine['SERVER_KIT_NTFY_TOPIC']] : []),
                '',
                "SERVER_KIT_1_ALIAS={$server->name}",
                "SERVER_KIT_1_TYPE={$server->type}",
                "SERVER_KIT_1_HOST={$server->host}",
                'SERVER_KIT_1_USER=root',
                'SERVER_KIT_1_PATH='.($server->path ?? '/var/www/app'),
                'SERVER_KIT_1_URL=',   // no domain: never the one in your .env, which may be a live site's
                "SERVER_KIT_1_BRANCH={$server->branch}",
                ...(($db = \PaulBonnette\ServerKit\Setup\Database::of($server)) !== null ? ["SERVER_KIT_1_DATABASE={$db}"] : []),
                ...($server->port !== 22 ? ["SERVER_KIT_1_PORT={$server->port}"] : []),
                '',
            ]));
        }

        // Its own .env; the project (its git, its front end, its config) stays yours.
        $this->laravel->useEnvironmentPath($this->dir);
        try {
            $this->reloadEnv();
            $resume ? $this->afterSetup() : $this->fromTheStart();
        } catch (SelftestFailed $failed) {
            $this->newLine();
            $this->components->error("selftest failed: {$failed->getMessage()}");
            $this->line("  <fg=gray>What it made is kept in {$this->dir}. Fix it, then carry on after setup: composer server selftest {$server->name} --resume</>");
            $this->line('  <fg=gray>A deploy key it gave the server stays until a selftest passes (or you delete it on the repository\'s deploy keys page).</>');

            return self::FAILURE;
        } finally {
            $this->laravel->useEnvironmentPath($envPath);
        }

        $this->carryBack(EnvFile::path($this->laravel));
        $this->removeDeployKey($repo);
        (new Process(['rm', '-rf', $this->dir]))->run();
        $this->newLine();
        $this->components->info("selftest passed: {$server->name} is set up, and server-kit did everything it should.");
        $this->line("  <fg=gray>.env now logs in to {$server->name} as {$this->admin}.</>");
        $this->line("  <fg=yellow>!</> The scheduler is off on {$server->name}, so the app's jobs didn't run during the test, and health says nothing runs it.");
        $this->line("    To use {$server->name} as a normal server: composer server setup {$server->name} (it turns the scheduler on).");
        $this->carryHostKey();

        return self::SUCCESS;
    }

    /** The server to test: never one marked production. */
    private function pick(ServerRepository $servers): ?Server
    {
        $named = $this->target('server-name');
        $all = $servers->all();
        if ($named !== null) {
            $server = $servers->find($named);
            if (self::isProduction($server)) {
                $this->components->error("{$server->name} is marked production: the selftest never runs on it.");

                return null;
            }

            return $server;
        }

        $candidates = array_filter($all, fn (Server $s) => ! self::isProduction($s));
        if ($candidates === []) {
            $this->components->error($all === []
                ? 'No servers yet: make a new one, then composer server add'
                : 'Every server is marked production, and the selftest never runs on one. Add a new one: composer server add');

            return null;
        }
        if (! $this->input->isInteractive()) {
            $this->components->error('Which server? Add --server=NAME.');

            return null;
        }
        $skipped = array_diff(array_keys($all), array_keys($candidates));
        if ($skipped !== []) {
            $this->line('<fg=gray>Not offered, marked production: '.implode(', ', $skipped).'</>');
        }

        return $candidates[$this->choice('Which server? It must be brand-new: the selftest changes it for good.', array_keys($candidates))];
    }

    /** Tagged production (SERVER_KIT_n_TAGS), or called production or prod. */
    public static function isProduction(Server $server): bool
    {
        return $server->hasTag('production') || $server->hasTag('prod') || in_array($server->name, ['production', 'prod'], true);
    }

    /** @return list<string> why the server isn't new; [] when it is */
    private function notNew(Server $server): array
    {
        $admin = escapeshellarg($this->admin);
        $path = escapeshellarg($server->path ?? '/var/www/app');
        $probe = $this->ssh()->script($server->withUser('root'), <<<SH
        id -u {$admin} >/dev/null 2>&1 && echo "found=the admin user {$this->admin} is there"
        [ -e /etc/server-kit ] && echo "found=server-kit has set it up (/etc/server-kit)"
        [ -e {$path} ] && echo "found=the app folder "{$path}" is there"
        for f in \$(find / -xdev -maxdepth 5 -name .env -type f \\( -path '/var/www/*' -o -path '/srv/*' -o -path '/home/*' -o -path '/opt/*' \\) 2>/dev/null | head -3); do echo "found=an app's .env: \$f"; done
        echo probe=done
        SH, 60);
        $probe->run();

        if (! str_contains($probe->getOutput(), 'probe=done')) {
            return ["root can't log in with your SSH key (server-kit's user command turns root login off, so it isn't new): "
                .(trim($probe->getErrorOutput()) ?: 'exit code '.$probe->getExitCode())];
        }

        return self::found($probe->getOutput());
    }

    /** @return list<string> why this isn't the server an earlier selftest set up; [] when it is */
    private function notOurs(Server $server): array
    {
        $env = self::readEnv("{$this->dir}/.env");
        $user = (string) ($env['SERVER_KIT_1_USER'] ?? $this->admin);
        // Its own deploy put an .env in the app folder; any other is someone's app.
        $app = escapeshellarg(($env['SERVER_KIT_1_PATH'] ?? '/var/www/app').'/*');
        $probe = $this->ssh()->script($server->withUser($user), 'if sudo -n test -f '.self::MARKER." ; then echo marker=yes; fi\n"
            .'for f in $(sudo -n find / -xdev -maxdepth 5 -name .env -type f \( -path \'/var/www/*\' -o -path \'/srv/*\' -o -path \'/home/*\' -o -path \'/opt/*\' \) ! -path '.$app.' 2>/dev/null | head -3); do echo "found=an app\'s .env: $f"; done'."\necho probe=done\n", 60);
        $probe->run();

        if (! str_contains($probe->getOutput(), 'probe=done')) {
            return ["{$user} can't log in: ".(trim($probe->getErrorOutput()) ?: 'exit code '.$probe->getExitCode())];
        }
        $problems = self::found($probe->getOutput());
        if (! str_contains($probe->getOutput(), 'marker=yes')) {
            $problems[] = 'no '.self::MARKER.': an earlier selftest of it would have left one';
        }

        return $problems;
    }

    /** @return list<string> */
    private static function found(string $output): array
    {
        preg_match_all('/^found=(.*)$/m', $output, $m);

        return $m[1];
    }

    private function ssh(): Ssh
    {
        return $this->laravel->make(Ssh::class);
    }

    private function fromTheStart(): void
    {
        $this->step('health on the new server: it finds what a new server lacks');
        $fresh = $this->health();
        $this->expect(($fresh['os']['status'] ?? '') === 'ok', 'os: '.($fresh['os']['message'] ?? 'no result'));
        foreach (['firewall', 'admin-user', 'ssh', 'fail2ban'] as $check) {
            $this->expect(($fresh[$check]['status'] ?? '') === 'fail', "{$check} on a new server should fail: ".($fresh[$check]['message'] ?? 'no result'));
        }

        // Marked before anything changes, so --resume knows the server.
        $mark = $this->ssh()->script($this->server(), 'mkdir -p /etc/server-kit && date -u > '.self::MARKER, 30);
        $mark->run();
        $this->expect($mark->isSuccessful(), 'could not write '.self::MARKER.': '.trim($mark->getErrorOutput()));

        $this->step("server user: {$this->admin} with sudo, then key-only SSH and no root login");
        $this->command('server:user', ['server-name' => $this->alias, '--yes' => true]);
        $this->expect(config("server-kit.servers.{$this->alias}.user") === $this->admin, ".env should log in as {$this->admin} now");
        $this->expect(! $this->sshAs('root', 'true')->isSuccessful(), 'root can still log in');
        $this->expect($this->sshAs($this->admin, 'sudo -n whoami')->getOutput() === "root\n", "{$this->admin} should have passwordless sudo");

        $this->step('server setup: everything the type needs');
        $setup = $this->command('server:setup', ['server-name' => $this->alias, '--yes' => true]);
        $this->expect(str_contains($setup, 'Some only pass after the app is deployed'), 'setup should say app-env and http wait for a deploy');
        $this->expect(str_contains($setup, "test message sent from {$this->alias}"), 'new login alerts should send a test message');
        $this->expect(config('server-kit.firewall.sources.admin') !== [], 'setup should let this computer in (SERVER_KIT_SSH_FROM)');

        $this->afterSetup();
    }

    /** From a set-up server on: what a new run checks after setup, and what --resume starts with. */
    private function afterSetup(): void
    {
        $this->step('health after setup');
        $this->expectHealthy($this->health(), 'after setup');

        $this->step('health --list: one line, with the counts');
        $list = $this->command('server:health', ['servers' => [$this->alias], '--list' => true], exit: 1);
        $this->expect((bool) preg_match('/^'.preg_quote($this->alias, '/').'\s+no domain\s+'.preg_quote($this->host, '/').'\s+\d+ ✓  \d+ !  1 ✗$/mu', $list), 'health --list should show one line: name, no domain, address, counts with 1 ✗');
        $this->expect(str_contains($list, "composer server health --server={$this->alias}"), 'health --list should say how to see the details');

        $this->step('server setup again: nothing to change, nothing breaks');
        $again = $this->command('server:setup', ['server-name' => $this->alias, '--yes' => true]);
        $this->expect(str_contains($again, 'login alerts already in place, nothing changed'), 'setup again should leave login alerts alone');
        $this->expect(! str_contains($again, 'test message sent'), 'setup again should send no test message');
        $this->expect(! str_contains($again, 'rebooting'), 'setup again should have nothing to reboot for');
        $this->expectHealthy($this->health(), 'after setup again');

        $this->step('server deploy: this project, from its repository, with its front end built here');
        $deploy = $this->command('server:deploy', ['server-name' => $this->alias, '--yes' => true, '--no-interaction' => true], exit: 1);
        $this->expect((bool) preg_match('/Deployed [0-9a-f]{7} to '.preg_quote($this->alias, '/').'/', $deploy), 'deploy should say what it deployed');
        $this->expect(str_contains($deploy, 'no domain, so nothing is served'), 'with no domain, deploy should say nothing is served (and exit 1)');
        $this->expectHealthy($this->health(), 'after deploy', deployed: true);
        $this->command('server:deploy', ['server-name' => $this->alias, '--yes' => true, '--no-interaction' => true], exit: 1);
        $this->expectHealthy($this->health(), 'after deploying again', deployed: true);

        $this->step('reboot: everything comes back by itself');
        $this->sshAs($this->admin, 'sudo -n systemctl reboot');
        sleep(15);
        $deadline = time() + 240;
        while (! $this->sshAs($this->admin, 'true')->isSuccessful()) {
            $this->expect(time() < $deadline, 'the server did not come back within 4 minutes of the reboot');
            sleep(5);
        }
        sleep(20);   // let services finish starting
        $this->expectHealthy($this->health(), 'after the reboot', deployed: true);

        $this->step('health --security: the security standard');
        $audit = $this->command('server:health', ['servers' => [$this->alias], '--security' => true]);
        $this->expect(str_contains($audit, 'No failures'), 'health --security should find no failures');
    }

    private function server(): Server
    {
        return $this->laravel->make(ServerRepository::class)->find($this->alias);
    }

    private function step(string $what): void
    {
        $this->newLine();
        $this->line("<options=bold>▶ {$what}</>");
    }

    private function expect(bool $ok, string $what): void
    {
        if (! $ok) {
            throw new SelftestFailed($what);
        }
    }

    /** @return array<string, array{status: string, message: string}> check name => result */
    private function health(): array
    {
        $buffer = new BufferedOutput;
        Artisan::call('server:health', ['servers' => [$this->alias], '--json' => true], $buffer);
        $report = json_decode($buffer->fetch(), true)[0] ?? null;
        $this->expect(is_array($report), 'health printed no report');
        $this->expect((bool) $report['reachable'], 'health could not reach the server: '.($report['error'] ?? ''));

        $results = [];
        foreach ($report['checks'] as $check) {
            $this->expect(! str_contains($check['message'], 'check crashed'), "{$check['check']}: {$check['message']}");
            $results[$check['check']] = ['status' => $check['status'], 'message' => $check['message']];
        }
        $counts = array_count_values(array_column($results, 'status'));
        $this->line('  '.implode('  ', array_map(fn ($s, $n) => "{$n} {$s}", array_keys($counts), $counts)));

        return $results;
    }

    /** Every check ok, except those EXPECTED_AFTER_SETUP names, which must be one of what it allows. */
    private function expectHealthy(array $results, string $when, bool $deployed = false): void
    {
        $expected = $deployed ? self::EXPECTED_AFTER_DEPLOY : self::EXPECTED_AFTER_SETUP;
        $yours = array_map(fn ($class) => $this->laravel->make($class)->name(), (array) config('server-kit.checks.add', []));
        $wrong = [];
        foreach ($results as $check => $result) {
            $allowed = $expected[$check] ?? ['ok'];
            if (! in_array($result['status'], $allowed, true)) {
                $wrong[] = "{$check}: {$result['status']} (expected ".implode(' or ', $allowed)."): {$result['message']}"
                    .(in_array($check, $yours, true) ? ' (your project\'s own check)' : '');
            }
        }
        $this->expect($wrong === [], "health {$when}:\n  ".implode("\n  ", $wrong)
            .($deployed ? "\n  (After a deploy a failure can be this project's, e.g. a value its .env needs: look before blaming server-kit.)" : ''));
    }

    /** The read-only key deploy gave the server, taken off the repository again (GitHub, with gh). */
    private function removeDeployKey(string $url): void
    {
        $repo = \PaulBonnette\ServerKit\Deploy\GitRemote::parse($url);
        $title = "server-kit: {$this->alias}";
        if ($repo === null || ! $repo->isGitHub()) {
            return;
        }
        $list = new Process(['gh', 'repo', 'deploy-key', 'list', '--repo', $repo->path, '--json', 'id,title']);
        try {
            $list->run();
        } catch (\Throwable) {
        }
        if (! $list->isSuccessful()) {
            $this->line("  <fg=yellow>!</> If deploy added a key called \"{$title}\" to {$repo->name()}, delete it: ".($repo->keysPage() ?? 'its deploy keys page'));

            return;
        }
        foreach ((array) json_decode($list->getOutput(), true) as $key) {
            if (($key['title'] ?? '') === $title) {
                $delete = new Process(['gh', 'repo', 'deploy-key', 'delete', (string) $key['id'], '--repo', $repo->path]);
                $delete->run();
                $this->line($delete->isSuccessful()
                    ? "  <fg=green>✓</> deploy key \"{$title}\" removed from {$repo->name()}"
                    : "  <fg=yellow>!</> couldn't remove deploy key \"{$title}\" from {$repo->name()}: delete it on ".($repo->keysPage() ?? 'its deploy keys page'));
            }
        }
    }

    /** Run a server-kit command, show its output as it comes, and return it. */
    private function command(string $command, array $arguments, int $exit = 0): string
    {
        $tee = new TeeOutput($this->output);
        $code = Artisan::call($command, $arguments, $tee);
        $this->expect($code === $exit, "{$command} exited with {$code} (expected {$exit})");
        $this->reloadEnv();

        return $tee->text;
    }

    private function sshAs(string $user, string $command): Process
    {
        $process = new Process(['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10', '-o', 'StrictHostKeyChecking=accept-new',
            '-o', "UserKnownHostsFile={$this->dir}/known_hosts", '-p', (string) $this->server()->port, "{$user}@{$this->host}", $command]);
        $process->setTimeout(60);
        $process->run();

        return $process;
    }

    /** What the commands wrote to the selftest's .env (login user, SSH_FROM, ntfy topic), as config. */
    private function reloadEnv(): void
    {
        $env = self::readEnv("{$this->dir}/.env");
        config([
            'server-kit.servers' => ServerList::fromEnv($env),
            'server-kit.firewall.sources.admin' => ServerList::addresses($env['SERVER_KIT_SSH_FROM'] ?? ''),
            'server-kit.notify.topic' => $env['SERVER_KIT_NTFY_TOPIC'] ?? null,
        ]);
    }

    /** @return array<string, string> */
    private static function readEnv(string $file): array
    {
        return is_file($file) ? Dotenv::parse((string) file_get_contents($file)) : [];
    }

    /** Into your .env: the server's new login user, and SSH_FROM and the ntfy topic when yours had none. */
    private function carryBack(string $file): void
    {
        if (! is_file($file)) {
            return;
        }
        $theirs = self::readEnv("{$this->dir}/.env");
        $mine = self::readEnv($file);
        $content = (string) file_get_contents($file);
        $content = EnvFile::setServerUser($content, $this->alias, $this->admin) ?? $content;
        if (trim($mine['SERVER_KIT_SSH_FROM'] ?? '') === '' && trim($theirs['SERVER_KIT_SSH_FROM'] ?? '') !== '') {
            $content = EnvFile::setGlobal($content, 'SSH_FROM', $theirs['SERVER_KIT_SSH_FROM'], '');
        }
        if (trim($mine['SERVER_KIT_NTFY_TOPIC'] ?? '') === '' && trim($theirs['SERVER_KIT_NTFY_TOPIC'] ?? '') !== '') {
            $content = EnvFile::setGlobal($content, 'NTFY_TOPIC', $theirs['SERVER_KIT_NTFY_TOPIC'], '# ntfy.sh topic for login alerts (secret: anyone with it can read them)');
        }
        file_put_contents($file, $content);
    }

    /**
     * The server's host key, as the selftest met it on the new server, into
     * your known_hosts in place of any older one for that address. A rebuilt
     * server keeps its address but gets a new key: otherwise your next SSH
     * (health, deploy) would warn that the key changed.
     */
    private function carryHostKey(): void
    {
        $keys = trim((string) @file_get_contents("{$this->dir}/known_hosts"));
        $file = $this->knownHosts;
        if ($keys === '' || $file === '') {
            return;
        }
        $port = $this->server()->port;
        $entry = $port === 22 ? $this->host : "[{$this->host}]:{$port}";
        if (is_file($file)) {
            (new Process(['ssh-keygen', '-R', $entry, '-f', $file]))->run();
            @unlink("{$file}.old");
        } else {
            @mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, $keys."\n", FILE_APPEND);
        @chmod($file, 0600);
        $this->line("  <fg=green>✓</> your known_hosts has {$this->alias}'s new host key (any older one for its address is gone)");
    }
}
