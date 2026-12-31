<?php

namespace PaulBonnette\ServerKit\Console;

use Dotenv\Dotenv;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Deploy\GitRemote;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Database;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * server-kit's release test, on a real, brand-new server, from any project
 * with server-kit installed. It deploys the test app (server-kit-testapp:
 * Laravel, Filament, a login, uploads), not your project, to a domain you give
 * it, and checks every result, in four parts:
 *
 *   1. setup: health on the new server, user, setup, SSH settings, open ports
 *      (port 80 only redirects), health, setup again
 *   2. deploy: HTTPS with a valid certificate, /selfcheck, health, deploy again
 *   3. the app: a login, uploads of every size to the public and private disks,
 *      what each visitor may open, deploy again, a reboot, a delete
 *   4. the other commands: info, list, run, path, branch, edit, key (a
 *      throwaway backup key, removed again), access, links, alerts, stats
 *   5. security: Laravel's log, the web server's and PHP's logs, who owns the
 *      app's files and who can read them, what the site serves (an uploaded
 *      .php never runs), health --security
 *
 *   composer server selftest            asks which server and its domain
 *   composer server selftest --resume   carries on after setup, after a failure
 *
 * It changes the server for good, so it refuses, before it changes anything:
 *   - a server tagged production, or called production or prod;
 *   - a server that isn't new: root can't log in with your key, the admin user
 *     is there, server-kit has set it up, or an app or its .env is there;
 *   - a domain that doesn't point at the server.
 * Then you type the server's name. It keeps its own .env, known_hosts and
 * copy of the test app, and gives the server no scheduler or queue workers.
 * At the end it writes the server's new login user back to your .env and the
 * server's new host key to your known_hosts, and removes the deploy key from
 * GitHub. Your project and its own settings aren't used or changed.
 */
class SelftestCommand extends Command
{
    use Targets;

    protected $signature = 'server:selftest
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--domain= : The test domain: its DNS must point at the server}
        {--app='.self::TEST_APP.' : The test app\'s repository}
        {--resume : Carry on after setup, on the server an earlier selftest set up (it stopped with a failure)}';

    protected $description = 'Test server-kit on a brand-new server, start to finish (never on production)';

    /** The app the selftest deploys: Laravel, Filament, a login, uploads, /selfcheck. */
    public const TEST_APP = 'https://github.com/PaulBonnette/server-kit-testapp';

    /** Where it goes on the server. */
    public const APP_PATH = '/var/www/server-kit-testapp';

    /** Said before the run and after it: keep in step with what the steps assert. */
    private const OVERVIEW = [
        'Setup' => 'admin user, key-only SSH, open ports, health; running it twice',
        'Deploy' => 'HTTPS with a valid certificate, plain HTTP only redirects, the app can write; deploying twice',
        'App' => 'login, uploads up to 60 MB, private files, a reboot, deleting',
        'Commands' => 'list, info, run, branch, edit, key, access, links, alerts, stats',
        'Security' => 'uploaded PHP, private files over the web, logs, file permissions',
    ];

    private const NO_SCHEDULER = 'SERVER_KIT_1_EXCUSE_SCHEDULER="the selftest runs no jobs"';

    private const NOT_CHECKED = 'PHPStan, Pint, tests and the pre-push hook (switched off here); the scheduler and queue workers; '
        .'the add, env, cache, config and ssh commands.';

    /** On the server: set by a selftest, so --resume only carries on there. */
    public const MARKER = '/etc/server-kit/selftest';

    /** Ports looked at from here: what a server could open by mistake. */
    public const PORTS = [21, 22, 23, 25, 80, 443, 3306, 5432, 6379, 8000, 8080, 9000, 11211];

    /** After setup, before a deploy: the checks that may be other than ok, and what they may be. */
    public const EXPECTED_AFTER_SETUP = [
        'firewall' => ['ok', 'warn'],   // warn: SSH from one address only, a lockout risk
        'swap' => ['ok', 'warn'],       // warn: a small test server that was short of memory during setup
        'accounts' => ['ok', 'warn'],   // warn: the cloud's own login (ubuntu)
        'access' => ['ok', 'warn'],     // warn: one key only
        'app-env' => ['fail'],          // no app deployed yet
        'deployed' => ['skip'],         // nothing deployed yet
        'storage' => ['skip'],          // nothing deployed yet
        'preflight' => ['skip'],        // no .env yet
        'backups' => ['fail'],          // the test app makes none
        'offsite' => ['skip'],          // so there is nothing to copy
        'restore-test' => ['skip'],     // or to restore
        // Nothing to serve yet: the web checks may say anything but crash.
        'http' => ['ok', 'warn', 'fail', 'skip'],
        'leaked-secrets' => ['ok', 'warn', 'fail', 'skip'],
        'sitemap-job' => ['ok', 'warn', 'fail', 'skip'],
        'sitemap' => ['ok', 'warn', 'fail', 'skip'],
        'broken-links' => ['ok', 'warn', 'fail', 'skip'],
        'security-txt' => ['ok', 'warn', 'fail', 'skip'],
        'contact-test' => ['ok', 'warn', 'fail', 'skip'],
        'certificate' => ['ok', 'warn', 'fail', 'skip'],
    ];

    /** A page as a browser asks for it: HTML, and redirects shown, not followed (a JSON request gets 401, not the login). */
    private const AS_BROWSER = ['allow_redirects' => false, 'headers' => ['Accept' => 'text/html']];

    /** The checks that look at the deployed app, not the server. */
    public const APP_CHECKS = ['app-env', 'deployed', 'storage', 'preflight', 'http', 'sitemap-job', 'sitemap', 'broken-links', 'security-txt', 'contact-test', 'leaked-secrets', 'certificate'];

    /** After a deploy: the site is there, so the web checks pass too. */
    public const EXPECTED_AFTER_DEPLOY = [
        'leaked-secrets' => ['ok', 'warn'],   // the test project's git
        'firewall' => ['ok', 'warn'],
        'swap' => ['ok', 'warn'],       // warn: a small test server that was short of memory during setup
        'accounts' => ['ok', 'warn'],   // warn: the cloud's own login (ubuntu)
        'access' => ['ok', 'warn'],
        'sitemap-job' => ['ok', 'warn', 'fail'],
        'sitemap' => ['ok', 'warn', 'fail'],    // the test app has no sitemap
        'broken-links' => ['ok', 'skip'],
        'security-txt' => ['ok', 'warn'],   // the test app has none
        'contact-test' => ['warn', 'skip'],   // nobody sends the test app a message
        'preflight' => ['ok', 'warn'],  // warn: the test app sends no real email
        'backups' => ['fail'],          // the test app makes none
        'offsite' => ['skip'],
        'restore-test' => ['skip'],
    ];

    private string $dir;

    private string $alias;

    private string $host;

    private string $admin;

    private string $domain = '';

    private string $appRepo = '';

    /** When this run started: logs are read from here on. */
    private int $started;

    /** Your known_hosts: the selftest uses its own, and gives yours the new key at the end. */
    private string $knownHosts = '';

    /** The test app's login. */
    private string $email = 'selftest@example.com';

    private string $password = '';

    /** @var array<string, array{public_url: ?string, private_url: ?string, public_file: ?string, private_file: ?string, sha1: string, id: int}> uploads that must stay */
    private array $uploads = [];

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
        if ($server->app !== 'laravel') {
            // The test app is a Laravel app on a domain: nothing in it fits a Python project yet.
            $this->components->error("selftest doesn't test {$server->type} servers yet: its test app is a Laravel app. Set up and deploy {$server->name} by hand, and check it with: composer server health --server={$server->name}");

            return self::FAILURE;
        }
        $this->alias = $server->name;
        $this->host = $server->host;
        $this->admin = (string) $server->setting('security.user', 'admin');
        $this->dir = sys_get_temp_dir().'/server-kit-selftest-'.substr(sha1($server->host), 0, 10);
        $this->appRepo = (string) $this->option('app');
        $this->started = time();
        $resume = (bool) $this->option('resume');
        // The app's jobs never run on a test server: no scheduler, no queue workers.
        // No checks before deploy: the selftest tests server-kit, not the test app.
        config(['server-kit.selftest' => true, 'server-kit.app.queue_workers' => 0, 'server-kit.app.before_deploy' => null,
            'server-kit.app.phpstan' => false, 'server-kit.app.pint' => false, 'server-kit.app.tests' => false]);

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
                $this->line('  <fg=gray>The selftest changes a server for good: rebuild it (Ubuntu 26.04, with your SSH key), then run it again.</>');
            }

            return self::FAILURE;
        }
        $this->line("  <fg=green>✓</> {$server->name} is ".($resume ? 'the server an earlier selftest set up' : 'brand-new: root logs in, nothing of server-kit or an app on it'));

        if (! $this->input->isInteractive()) {
            $this->components->error('The selftest asks you to type the server\'s name: run it in a terminal.');

            return self::FAILURE;
        }

        // 2. The domain, pointing at the server: Let's Encrypt allows few failed tries.
        $this->domain = $resume
            ? (string) parse_url((string) (self::readEnv("{$this->dir}/.env")['SERVER_KIT_1_URL'] ?? ''), PHP_URL_HOST)
            : self::host((string) ($this->option('domain') ?: $this->ask('The test domain (its DNS must point at '.$server->host.')')));
        if ($this->domain === '') {
            $this->components->error('The selftest needs a domain that points at the server, e.g. test.example.com.');

            return self::FAILURE;
        }
        [$dns, $found] = Dns::check($this->domain, $server);
        if ($dns !== Dns::HERE) {
            $this->components->error(Dns::describe($dns, $this->domain, $found, $server).': nothing was changed.');

            return self::FAILURE;
        }
        $this->line('  <fg=green>✓</> '.Dns::describe($dns, $this->domain, $found, $server));

        // 3. The test app, in a folder of its own: your project isn't deployed or changed.
        // Cloned the first time; brought up to date on --resume, so a fix pushed to it is tested.
        $app = "{$this->dir}/app";
        $get = is_dir("{$app}/.git")
            ? new Process(['git', 'pull', '--quiet', '--ff-only'], $app, ['GIT_TERMINAL_PROMPT' => '0'], null, 300)
            : new Process(['git', 'clone', '--quiet', $this->appRepo, $app], null, ['GIT_TERMINAL_PROMPT' => '0'], null, 300);
        $get->run();
        if (! $get->isSuccessful()) {
            $this->components->error("Couldn't get the test app from {$this->appRepo}: ".trim($get->getErrorOutput()));

            return self::FAILURE;
        }
        $this->line("  <fg=green>✓</> the test app, from {$this->appRepo}");

        // 4. You say so, by name.
        $this->newLine();
        $this->line("  The selftest sets up {$server->name} ({$server->host}) as a {$server->type} server, deploys the test app to");
        $this->line("  https://{$this->domain} (without the scheduler or queue workers), logs in, uploads files, reboots it,");
        $this->line('  and leaves it set up. Your project and its .env are only used for your settings and the server\'s new login.');
        $this->newLine();
        $this->line('  What it checks:');
        foreach (self::OVERVIEW as $part => $checks) {
            $this->line(sprintf('    <options=bold>%-10s</> %s', $part, $checks));
        }
        $this->line('  <fg=gray>Not checked: '.self::NOT_CHECKED.'</>');
        $this->newLine();
        if (trim((string) $this->ask("Type {$server->name} to go on")) !== $server->name) {
            $this->components->warn('Not the name: nothing was changed.');

            return self::FAILURE;
        }

        // 5. Its own .env: your SSH_FROM and ntfy topic, the server, the test domain.
        $envPath = $this->laravel->environmentPath();
        $mine = self::readEnv(EnvFile::pathFor($this->laravel, $server));
        // setup and deploy want to know where the code comes from: the test app's repository.
        $source = GitRemote::parse($this->appRepo) !== null ? $this->appRepo : $app;
        if (! $resume) {
            file_put_contents("{$this->dir}/.env", self::testEnv($server, $mine, $this->domain, $source));
        } elseif (! isset(self::readEnv("{$this->dir}/.env")['SERVER_KIT_1_SOURCE'])) {
            file_put_contents("{$this->dir}/.env", "\nSERVER_KIT_1_SOURCE={$source}\n", FILE_APPEND);   // written by an earlier version
        }
        if (! str_contains((string) file_get_contents("{$this->dir}/.env"), self::NO_SCHEDULER)) {
            file_put_contents("{$this->dir}/.env", "\n".self::NO_SCHEDULER."\n", FILE_APPEND);
        }

        $this->laravel->useEnvironmentPath($this->dir);
        config(['server-kit.project' => $app, 'server-kit.stay_here' => true]);   // deploys the test app from here, whatever folder lists the server
        try {
            $this->reloadEnv();
            if (! $resume) {
                $this->fromTheStart();
            } elseif (! is_file("{$this->dir}/setup-done")) {
                $this->setUpServer(first: false);
            }
            $this->afterSetup();
            $this->deploy();
            $this->theApp();
            $this->otherCommands();
            $this->security();
        } catch (SelftestFailed $failed) {
            $this->newLine();
            $this->components->error("selftest failed: {$failed->getMessage()}");
            $this->line("  <fg=gray>What it made is kept in {$this->dir}. Fix it, then carry on after setup: composer server selftest {$server->name} --resume</>");
            $this->line('  <fg=gray>Or rebuild the server and start again. A deploy key it gave the server stays until a selftest passes (or you delete it on the repository\'s deploy keys page).</>');

            return self::FAILURE;
        } finally {
            $this->laravel->useEnvironmentPath($envPath);
            config(['server-kit.project' => null, 'server-kit.stay_here' => null]);
        }

        $env = EnvFile::pathFor($this->laravel, $server);
        $this->carryBack($env);
        $this->removeDeployKey($this->appRepo);
        (new Process(['rm', '-rf', $this->dir]))->run();
        $this->newLine();
        $this->components->info("selftest passed: {$server->name} is set up, the test app works at https://{$this->domain}, and server-kit did everything it should.");
        $this->line('  Checked: '.implode(', ', array_map('lcfirst', array_keys(self::OVERVIEW))).($resume ? ' (setup only in part: --resume starts after it)' : '').'.');
        $this->line('  <fg=yellow>Not checked: '.self::NOT_CHECKED.'</>');
        $this->line("  <fg=gray>{$env} now logs in to {$server->name} as {$this->admin}. Rebuild it before the next selftest.</>");
        $this->carryHostKey();

        return self::SUCCESS;
    }

    /**
     * The selftest's own .env: your SSH_FROM and ntfy topic, the server and the test domain.
     *
     * @param  array<string, string>  $mine  your project's .env
     */
    public static function testEnv(Server $server, array $mine, string $domain, string $source): string
    {
        return implode("\n", [
            'SERVER_KIT_SSH_FROM='.($mine['SERVER_KIT_SSH_FROM'] ?? ''),
            ...(isset($mine['SERVER_KIT_NTFY_TOPIC']) ? ['SERVER_KIT_NTFY_TOPIC='.$mine['SERVER_KIT_NTFY_TOPIC']] : []),
            '',
            "SERVER_KIT_1_ALIAS={$server->name}",
            "SERVER_KIT_1_TYPE={$server->type}",
            "SERVER_KIT_1_HOST={$server->host}",
            'SERVER_KIT_1_USER=root',
            "SERVER_KIT_1_URL=https://{$domain}",
            "SERVER_KIT_1_SOURCE={$source}",
            'SERVER_KIT_1_BRANCH=main',
            self::NO_SCHEDULER,
            ...(($db = Database::of($server)) !== null ? ["SERVER_KIT_1_DATABASE={$db}"] : []),
            ...($server->port !== 22 ? ["SERVER_KIT_1_PORT={$server->port}"] : []),
            '',
        ]);
    }

    /** What `health --list` prints for one server: name, domain, address, (tags, ports,) counts. */
    public static function listLine(string $alias, string $host): string
    {
        return '/^'.preg_quote($alias, '/').' +\S.*?[@ ]'.preg_quote($host, '/').'(:\d+)? +(\S.*? +)?\d+( +\d+){0,2}$/mu';
    }

    /** "https://Test.Example.com/x" => "test.example.com" */
    public static function host(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $host = str_contains($domain, '://') ? (string) parse_url($domain, PHP_URL_HOST) : explode('/', $domain)[0];

        return preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) ? $host : '';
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
        // The test app's folder, and the one your .env names for this server.
        $folders = implode(' ', array_map('escapeshellarg', array_unique(array_filter([self::APP_PATH, $server->path]))));
        $probe = $this->ssh()->script($server->withUser('root'), <<<SH
        id -u {$admin} >/dev/null 2>&1 && echo "found=the admin user {$this->admin} is there"
        [ -e /etc/server-kit ] && echo "found=server-kit has set it up (/etc/server-kit)"
        for p in {$folders}; do [ -e "\$p" ] && echo "found=the app folder \$p is there"; done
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
        $app = escapeshellarg(($env['SERVER_KIT_1_PATH'] ?? self::APP_PATH).'/*');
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

    // ── Part 1: setup ───────────────────────────────────────────────────────

    private function fromTheStart(): void
    {
        $this->part('1. setup');

        $this->step('health on the new server: it finds what a new server lacks', 'Before setup, the firewall, admin user, SSH and fail2ban checks must fail, and the operating system check pass.');
        $fresh = $this->health();
        $this->expect(($fresh['os']['status'] ?? '') === 'ok', 'os: '.($fresh['os']['message'] ?? 'no result'));
        foreach (['firewall', 'admin', 'ssh', 'fail2ban'] as $check) {
            $this->expect(($fresh[$check]['status'] ?? '') === 'fail', "{$check} on a new server should fail: ".($fresh[$check]['message'] ?? 'no result'));
        }

        // Marked before anything changes, so --resume knows the server.
        $mark = $this->ssh()->script($this->server(), 'mkdir -p /etc/server-kit && date -u > '.self::MARKER, 30);
        $mark->run();
        $this->expect($mark->isSuccessful(), 'could not write '.self::MARKER.': '.trim($mark->getErrorOutput()));

        $this->step("server user: {$this->admin} with sudo, then key-only SSH and no root login", 'Root can no longer log in; the admin user logs in and has sudo without a password; .env uses that user.');
        $this->command('server:user', ['server-name' => $this->alias, '--yes' => true]);
        $this->expect(config("server-kit.servers.{$this->alias}.user") === $this->admin, ".env should log in as {$this->admin} now");
        $this->expect(! $this->sshAs('root', 'true')->isSuccessful(), 'root can still log in');
        $this->expect($this->sshAs($this->admin, 'sudo -n whoami')->getOutput() === "root\n", "{$this->admin} should have passwordless sudo");
        $this->pass("root can't log in; {$this->admin} logs in with your key and has sudo");

        $this->setUpServer(first: true);
    }

    /** @param  bool  $first  false = --resume, where an earlier try may have installed the alerts already */
    private function setUpServer(bool $first): void
    {
        $this->step('server setup: everything the type needs', 'setup finishes, lets this computer in over SSH and, with an ntfy topic, sends a test alert.');
        $setup = $this->command('server:setup', ['server-name' => $this->alias, '--yes' => true]);
        $this->expect(! $first || str_contains($setup, "test message sent from {$this->alias}") || config('server-kit.notify.topic') === null, 'new login alerts should send a test message');
        $this->expect(config('server-kit.firewall.sources.admin') !== [], 'setup should let this computer in (SERVER_KIT_SSH_FROM)');
        file_put_contents("{$this->dir}/setup-done", '');
    }

    /** From a set-up server on: what a new run checks after setup, and what --resume starts with. */
    private function afterSetup(): void
    {
        $this->step('SSH: no root, no passwords', 'The SSH server\'s own settings refuse root, passwords, keyboard-interactive and empty passwords.');
        $sshd = $this->remote('sudo -n sshd -T 2>/dev/null | grep -E "^(permitrootlogin|passwordauthentication|kbdinteractiveauthentication|permitemptypasswords) "');
        foreach (['permitrootlogin', 'passwordauthentication', 'kbdinteractiveauthentication', 'permitemptypasswords'] as $setting) {
            $this->expect((bool) preg_match("/^{$setting} no$/m", $sshd), "sshd: {$setting} should be no:\n".trim($sshd));
        }
        $this->pass('sshd: root login, passwords and keyboard-interactive are off');

        $this->step('open ports, from this computer: only what the type needs', 'Of the ports tried from here, only the ones this server type needs answer.');
        $expected = self::expectedPorts($this->server());
        $open = $this->openPorts();
        $this->expect($open === $expected, 'open ports: '.(implode(', ', $open) ?: 'none').'; expected only '.implode(', ', $expected));
        $this->pass('open: '.implode(', ', $open).'; closed: '.implode(', ', array_diff(self::PORTS, $open)));

        $this->step('health after setup', 'Every health check passes, apart from those expected to wait for the first deploy.');
        $this->expectHealthy($this->health(), 'after setup');

        $this->step('health --list: one line, with the counts', 'The server is shown on one line with its name, domain, address and counts.');
        $list = $this->command('server:health', ['servers' => [$this->alias], '--list' => true], exit: null);
        $this->expect((bool) preg_match(self::listLine($this->alias, $this->host), $list), "health --list should show one line: name, domain, address, then how many passed, warned and failed:\n".trim($list));

        $this->step('server setup again: nothing to change, nothing breaks', 'A second setup sends no test alert, asks for no reboot, leaves upload limits alone and health stays good.');
        $again = $this->command('server:setup', ['server-name' => $this->alias, '--yes' => true]);
        $this->expect(! str_contains($again, 'test message sent'), 'setup again should send no test message');
        $this->expect(! str_contains($again, 'rebooting'), 'setup again should have nothing to reboot for');
        $this->expect(! str_contains($again, 'accepts uploads up to'), 'setup again should leave the PHP upload limits alone');
        $this->expectHealthy($this->health(), 'after setup again');
    }

    // ── Part 2: deploy ──────────────────────────────────────────────────────

    private function deploy(): void
    {
        $this->part('2. deploy');

        $this->step("server deploy: the test app, to https://{$this->domain}, its front end built here", 'The site answers over HTTPS with a valid certificate, the app can write everything it needs, and plain HTTP only redirects.');
        $deploy = $this->command('server:deploy', ['server-name' => $this->alias, '--yes' => true, '--no-interaction' => true]);
        $this->expect((bool) preg_match('/Deployed [0-9a-f]{7} to '.preg_quote($this->alias, '/').'/', $deploy), 'deploy should say what it deployed');
        $this->expectSite('after deploy');
        $this->expectHealthy($this->health(), 'after deploy', deployed: true);

        $this->step('server deploy again: nothing breaks', 'Deploying the same code again leaves the site and health good.');
        $this->command('server:deploy', ['server-name' => $this->alias, '--yes' => true, '--no-interaction' => true]);
        $this->expectSite('after deploying again');
        $this->expectHealthy($this->health(), 'after deploying again', deployed: true);
    }

    /** HTTPS with a valid certificate, /selfcheck passes as www-data, nothing served over plain HTTP. */
    private function expectSite(string $when): void
    {
        $home = $this->http()->get('/');
        $this->expect($home->getStatusCode() === 200, "{$when}: https://{$this->domain}/ answered {$home->getStatusCode()}");
        $this->pass("https://{$this->domain}/ answers 200, with a valid certificate");

        $check = $this->http()->get('/selfcheck');
        $json = json_decode((string) $check->getBody(), true);
        $this->expect($check->getStatusCode() === 200 && ($json['ok'] ?? false) === true,
            "{$when}: /selfcheck answered {$check->getStatusCode()}: ".json_encode($json['checks'] ?? (string) $check->getBody()));
        $this->expect(($json['user'] ?? null) === 'www-data', "{$when}: PHP runs as ".($json['user'] ?? 'unknown').', not www-data');
        $this->pass('/selfcheck: PHP (www-data) writes the database, session, cache, log, both disks, uploads and views');

        if (! in_array(80, self::expectedPorts($this->server()), true)) {
            $this->expect(! self::connects($this->domain, 80), "{$when}: http://{$this->domain} answers, with port 80 meant to be closed");
            $this->pass("http://{$this->domain} doesn't answer");

            return;
        }
        $plain = $this->http()->get("http://{$this->domain}/selfcheck", self::AS_BROWSER);
        $to = $plain->getHeaderLine('Location');
        $this->expect(in_array($plain->getStatusCode(), [301, 308], true) && $to === "https://{$this->domain}/selfcheck" && (string) $plain->getBody() === '',
            "{$when}: http://{$this->domain}/selfcheck should only redirect to https, but answered {$plain->getStatusCode()} {$to}");
        $this->expect(str_contains($home->getHeaderLine('Strict-Transport-Security'), 'max-age='), "{$when}: https://{$this->domain}/ sends no Strict-Transport-Security header");
        $this->pass("http://{$this->domain} only redirects to https, and browsers are told to stay there");
    }

    // ── Part 3: the app ─────────────────────────────────────────────────────

    private function theApp(): void
    {
        $this->part('3. the app: login and uploads');

        $this->step('a login for the test app', 'A user with a new random password can be made on the server.');
        $this->password = bin2hex(random_bytes(12));
        $made = $this->remote($this->inApp('printf %s '.escapeshellarg($this->password).' | sudo -n -u '.escapeshellarg($this->appUser()).' php artisan testapp:user '.escapeshellarg($this->email)));
        $this->expect(str_contains($made, "Login ready: {$this->email}"), 'testapp:user: '.trim($made));
        $this->pass("{$this->email}, with a new random password");

        $this->step('logging in', 'The admin panel asks for a login, a wrong password is refused and the right one works.');
        $panel = $this->http()->get('/admin', self::AS_BROWSER);
        $this->expect($panel->getStatusCode() === 302 && str_contains($panel->getHeaderLine('Location'), '/admin/login'), "/admin, logged out, answered {$panel->getStatusCode()} (expected a redirect to the login)");
        $login = $this->http()->get('/admin/login');
        $this->expect($login->getStatusCode() === 200, "/admin/login answered {$login->getStatusCode()}");
        $this->pass('the Filament panel asks for a login');

        [$client, $token] = $this->session();
        $wrong = $client->post('/exercise/login', ['headers' => ['X-CSRF-TOKEN' => $token], 'json' => ['email' => $this->email, 'password' => 'not-the-password']]);
        $this->expect($wrong->getStatusCode() === 422, "a wrong password answered {$wrong->getStatusCode()} (expected 422)");
        $this->pass('a wrong password is refused');
        [$client, $token] = $this->login();
        $this->pass('the right password logs in');

        $this->step('uploads: public and private files of 100 KB, 10 MB and 60 MB', 'Each file is accepted and downloads again byte for byte.');
        foreach (['100k' => 100 * 1024, '10m' => 10 * 1024 * 1024] as $name => $bytes) {
            $this->upload($client, $token, $name, $this->file($name, $bytes), both: true);
        }
        $big = $this->file('60m', 60 * 1024 * 1024);
        $this->upload($client, $token, '60m-public', $big, field: 'public_file');
        $this->upload($client, $token, '60m-private', $big, field: 'private_file');

        $this->step('an upload over the limit is refused, not an error', 'A 70 MB file is turned away with a proper answer (413 or 422), not a server error.');
        $over = $this->send($client, $token, 'too big', ['public_file' => $this->file('70m', 70 * 1024 * 1024)]);
        $status = $over->getStatusCode();
        $this->expect(in_array($status, [413, 422], true), "a 70 MB upload answered {$status} (expected 422, or 413 from the web server): ".substr((string) $over->getBody(), 0, 200));
        $this->pass("a 70 MB upload answers {$status}");

        $this->step('who may open what', 'Without a login, public files open and private ones go to the login page.');
        $this->expectUploads($client, 'after uploading');
        $stranger = $this->http();
        foreach ($this->uploads as $name => $upload) {
            if ($upload['private_url'] !== null) {
                $r = $stranger->get($upload['private_url'], self::AS_BROWSER);
                $this->expect($r->getStatusCode() === 302 && str_contains($r->getHeaderLine('Location'), '/admin/login'), "{$name}: a private file, logged out, answered {$r->getStatusCode()} (expected a redirect to the login)");
            }
            if ($upload['public_url'] !== null) {
                $this->expect($this->sha1Of($stranger, $upload['public_url']) === $upload['sha1'], "{$name}: a public file, logged out, isn't the file uploaded");
            }
        }
        $this->pass('logged out: public files open, private ones go to the login');

        $this->step('server deploy again, with uploads: they stay', 'Files uploaded before the deploy still open unchanged, and new uploads work.');
        $this->command('server:deploy', ['server-name' => $this->alias, '--yes' => true, '--no-interaction' => true]);
        $this->expectSite('after deploying with uploads');
        $this->expectUploads($client, 'after deploying again');
        $this->upload($client, $token, 'after-deploy', $this->file('100k', 100 * 1024), both: true);

        $this->step('reboot: everything comes back by itself', 'The server is back within 4 minutes and the site, login, uploads and health work without help.');
        $this->reboot();
        $this->expectSite('after the reboot');
        [$client, $token] = $this->login();
        $this->expectUploads($client, 'after the reboot');
        $this->upload($client, $token, 'after-reboot', $this->file('100k', 100 * 1024), both: true);
        $this->expectHealthy($this->health(), 'after the reboot', deployed: true);

        $this->step('deleting a document deletes its files', 'Its files are gone from the server and the public link answers 404.');
        $gone = $this->uploads['10m'];
        unset($this->uploads['10m']);
        $delete = $client->delete("/exercise/documents/{$gone['id']}", ['headers' => ['X-CSRF-TOKEN' => $token]]);
        $this->expect($delete->getStatusCode() === 200, "deleting answered {$delete->getStatusCode()}: ".substr((string) $delete->getBody(), 0, 200));
        $left = $this->remote($this->inApp('for f in '.escapeshellarg("storage/app/public/{$gone['public_file']}").' '.escapeshellarg("storage/app/private/{$gone['private_file']}").'; do sudo -n test -e "$f" && echo "still=$f"; done; true'));
        $this->expect(! str_contains($left, 'still='), 'deleted files are still on the server: '.trim($left));
        $this->expect($this->http()->get($gone['public_url'])->getStatusCode() === 404, 'a deleted public file is still served');
        $this->pass('the document and both its files are gone');
    }

    /** A new upload, checked: it saves, and each file comes back as it went. */
    private function upload(Client $client, string $token, string $name, string $file, bool $both = false, string $field = 'public_file'): void
    {
        $fields = $both ? ['public_file' => $file, 'private_file' => $file] : [$field => $file];
        $response = $this->send($client, $token, $name, $fields);
        $json = json_decode((string) $response->getBody(), true);
        $this->expect($response->getStatusCode() === 201 && is_array($json), "{$name}: uploading ".self::size(filesize($file)).' answered '.$response->getStatusCode().': '.substr((string) $response->getBody(), 0, 300));

        $this->uploads[$name] = [
            'id' => (int) $json['id'],
            'public_url' => $json['public_url'] ?? null,
            'private_url' => $json['private_url'] ?? null,
            'public_file' => $json['public_file'] ?? null,
            'private_file' => $json['private_file'] ?? null,
            'sha1' => sha1_file($file),
        ];
        foreach (['public_url', 'private_url'] as $url) {
            if ($this->uploads[$name][$url] !== null) {
                $this->expect($this->sha1Of($client, $this->uploads[$name][$url]) === $this->uploads[$name]['sha1'], "{$name}: the {$url} doesn't give back the file uploaded");
            }
        }
        $this->pass("{$name}: ".self::size(filesize($file)).' to the '.($both ? 'public and private disks' : str_replace('_file', '', $field).' disk').', and back');
    }

    /** @param  array<string, string>  $files  field => local file */
    private function send(Client $client, string $token, string $title, array $files): ResponseInterface
    {
        $multipart = [['name' => 'title', 'contents' => $title]];
        foreach ($files as $field => $file) {
            $multipart[] = ['name' => $field, 'contents' => Utils::tryFopen($file, 'r'), 'filename' => basename($file)];
        }

        return $client->post('/exercise/documents', ['headers' => ['X-CSRF-TOKEN' => $token], 'multipart' => $multipart]);
    }

    /** Every upload so far still opens, unchanged. */
    private function expectUploads(Client $client, string $when): void
    {
        foreach ($this->uploads as $name => $upload) {
            foreach (['public_url', 'private_url'] as $url) {
                if ($upload[$url] !== null) {
                    $this->expect($this->sha1Of($client, $upload[$url]) === $upload['sha1'], "{$when}: {$name}'s {$url} doesn't give back the file uploaded");
                }
            }
        }
        $this->pass($when.': all '.count($this->uploads).' uploads open, unchanged');
    }

    // ── Part 4: the other commands ──────────────────────────────────────────

    private function otherCommands(): void
    {
        $this->part('4. the other commands');
        $name = $this->alias;

        $this->step('list, and list --ping', 'The list shows the server with its type and domain.');
        $list = $this->command('server:list', ['--ping' => true]);
        $this->expect((bool) preg_match('/\b'.preg_quote($name, '/').'\b.*\b'.preg_quote($this->server()->type, '/').'\b/u', $list), "list should show {$name} and its type");
        $this->expect(str_contains($list, $this->domain), "list should show {$name}'s domain");
        $this->pass("{$name}, its type and domain");

        $this->step('info: what the server is and what is on it', 'info names the server\'s type, domain and operating system.');
        $info = $this->command('server:info', ['servers' => [$name]]);
        foreach ([$this->server()->type, $this->domain, 'Ubuntu'] as $expected) {
            $this->expect(str_contains($info, $expected), "info should mention {$expected}");
        }
        $this->pass('type, domain, operating system');

        $this->step('run: one command on the server', 'A command\'s output comes back, and so does the exit code of a failing one.');
        $run = $this->command('server:run', ['words' => [$name, 'uname', '-s']]);
        $this->expect(str_contains($run, 'Linux') && str_contains($run, '(exit 0)'), "run should print Linux and exit 0:\n".trim($run));
        $failed = $this->command('server:run', ['words' => [$name, 'false']], exit: 1);
        $this->expect(str_contains($failed, '(exit 1)'), 'run should pass on a failing command\'s exit code');
        $this->pass('its output, and its exit code when it fails');

        $this->step('branch: shown as set', 'The branch to deploy is main.');
        $this->expect(str_contains($this->command('server:branch', ['--server' => $name]), 'main'), 'branch should show main');
        $this->pass('main');

        $this->step('edit: a change is saved to .env', 'Tags set with edit are saved, and can be cleared.');
        $this->command('server:edit', ['server-name' => $name, '--tags' => 'selftest,edited']);
        $this->expect($this->server()->hasTag('edited'), 'edit --tags should save the tags');
        $this->command('server:edit', ['server-name' => $name, '--tags' => '-']);
        $this->expect(! $this->server()->hasTag('edited'), 'edit --tags=- should clear them');
        $this->pass('tags set, then cleared');

        $this->step('key: a throwaway backup key, added, logging in, then removed', 'A second SSH key can be added, logs in and has sudo.');
        $key = "{$this->dir}/backup_ed25519";
        @unlink($key);
        @unlink("{$key}.pub");
        $gen = new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'server-kit selftest backup', '-f', $key]);
        $gen->run();
        $this->expect($gen->isSuccessful(), 'ssh-keygen: '.trim($gen->getErrorOutput()));
        $added = $this->command('server:key', ['server-name' => $name, '--add' => "{$key}.pub"]);
        $this->expect(str_contains($added, 'the new key logs in, and sudo works'), 'key --add: the new key should log in, with sudo');
        $this->expect(str_contains($added, 'server-kit selftest backup'), 'key should list the new key');

        $this->step('access: every key logs in', 'Both keys get in. The selftest then removes the throwaway key itself, and yours still logs in.');
        $access = $this->command('server:access', ['servers' => [$name], '--key' => [$key]]);
        $this->expect(str_contains($access, 'Every key gets in.'), 'access should say every key gets in');
        $public = trim((string) file_get_contents("{$key}.pub"));
        $this->remote('f=~/.ssh/authorized_keys; grep -vF '.escapeshellarg(explode(' ', $public)[1]).' "$f" > "$f.selftest" && cat "$f.selftest" > "$f" && rm -f "$f.selftest"');
        $this->expect(! str_contains($this->command('server:key', ['server-name' => $name]), 'server-kit selftest backup'), 'the throwaway key should be gone');
        $this->expect($this->sshAs($this->admin, 'true')->isSuccessful(), 'your own key should still log in');
        $this->pass('added, logged in with sudo, removed; your key still logs in');

        $this->step("links: every link on the test app's pages", 'At least one page is read and no link on it is broken.');
        $buffer = new BufferedOutput;
        Artisan::call('server:links', ['servers' => [$name], '--json' => true], $buffer);
        $json = $buffer->fetch();
        $links = json_decode($json, true)[$name] ?? null;   // keyed by server name
        $this->expect(is_array($links) && ($links['pages'] ?? 0) > 0, 'links read no pages: '.substr(trim($json), 0, 300));
        $this->expect(($links['broken'] ?? []) === [], 'broken links: '.json_encode($links['broken'] ?? null));
        $this->pass("{$links['pages']} pages, {$links['checked']} links, none broken");

        $this->step('alerts --test: a message from the server', 'The server says it sent a test alert. Whether it reaches your phone is for you to see.');
        if (config('server-kit.notify.topic') === null) {
            $this->line('  <fg=gray>– skipped: no SERVER_KIT_NTFY_TOPIC in your .env</>');
        } else {
            $alerts = $this->command('server:alerts', ['servers' => [$name], '--test' => true]);
            $this->expect(str_contains($alerts, 'test message sent'), 'alerts --test should send a test message');
            $this->pass('sent: look for it on your phone');
        }

        $this->step('stats --trend: the daily visitor summaries are in place', 'The daily summaries setup installs are found. Visitor numbers aren\'t checked.');
        $stats = $this->command('server:stats', ['name' => $name, '--trend' => true], exit: null);
        $this->expect(str_contains($stats, 'No finished day') || str_contains($stats, 'Daily summaries on'), 'stats --trend should find the daily summaries setup installs: '.trim($stats));
        $this->pass('summaries installed (the first finished day is added after midnight UTC)');

        $this->step('ssh: interactive only', 'Not tested: it needs you at the keyboard.');
        $this->line('  <fg=gray>– not run here: it opens a shell. Try it yourself: composer server ssh '.$name.'</>');
    }

    // ── Part 5: security ────────────────────────────────────────────────────

    private function security(): void
    {
        $this->part('5. security: logs, files, what the site serves');
        [$client, $token] = $this->login();

        $this->step('an uploaded .php file is never run', 'A PHP file uploaded to the site is refused, or sent back as a file without running.');
        $php = "{$this->dir}/files/shell.php";
        file_put_contents($php, "<?php echo 'SERVER'.'KIT-RAN-'.(6*7);\n");
        $response = $this->send($client, $token, 'php', ['public_file' => $php]);
        $json = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() === 201 && ($json['public_url'] ?? null) !== null) {
            $served = $this->http()->get($json['public_url']);
            $this->expect(! str_contains((string) $served->getBody(), 'SERVERKIT-RAN-42'), "{$json['public_url']}: the uploaded PHP ran on the server: PHP must never run in storage/");
            $client->delete("/exercise/documents/{$json['id']}", ['headers' => ['X-CSRF-TOKEN' => $token]]);
            $this->pass('uploaded to public storage and fetched: served as a file ('.$served->getStatusCode().'), not run');
        } else {
            $this->pass("the app refused it ({$response->getStatusCode()})");
        }

        $this->step('what the site must never serve', '.env, git and composer files, logs, the database and private storage can\'t be downloaded.');
        $open = [];
        foreach (['/.env', '/.env.example', '/.git/config', '/.git/HEAD', '/composer.json', '/composer.lock', '/package.json', '/artisan',
            '/storage/logs/laravel.log', '/storage/app/private/', '/database/database.sqlite', '/vendor/autoload.php', '/index.php/../.env', '/.user.ini', '/phpinfo.php'] as $path) {
            $status = $this->http()->get($path, self::AS_BROWSER)->getStatusCode();
            if ($status === 200) {
                $open[] = $path;
            }
        }
        $this->expect($open === [], 'anyone can download: '.implode(', ', $open));
        $this->pass('none of .env, .git, composer files, logs, the database or private storage');

        $this->step('the logs: no errors, no permission problems', 'Nothing logged since this run started is an error or a permission problem.');
        $logs = $this->remote($this->logsScript());
        $problems = [];
        foreach (['laravel' => "Laravel's log", 'journal' => 'the web server or PHP-FPM', 'fpm' => "PHP-FPM's log", 'nginx' => "nginx's error log", 'denied' => 'permission denied'] as $key => $where) {
            preg_match_all("/^{$key}=(.*)$/m", $logs, $m);
            foreach ($m[1] as $line) {
                $problems[] = "{$where}: {$line}";
            }
        }
        $this->expect(str_contains($logs, 'logs=done'), "couldn't read the logs: ".trim($logs));
        $this->expect($problems === [], "errors in the logs:\n  ".implode("\n  ", array_slice($problems, 0, 15)));
        $this->pass("Laravel's log, the web server's, PHP-FPM's: no errors, nothing denied");

        $this->step("the app's files: owners and permissions", 'Nothing is owned by root or writable by everyone, only the app can read .env, and PHP can write where it must.');
        $files = $this->remote($this->filesScript());
        $this->expect(str_contains($files, 'files=done'), "couldn't look at the app's files: ".trim($files));
        preg_match_all('/^bad=(.*)$/m', $files, $m);
        $this->expect($m[1] === [], "the app's files:\n  ".implode("\n  ", array_slice($m[1], 0, 15)));
        $this->pass('nothing owned by root or writable by everyone; .env readable by the app only; storage group-writable for PHP, setgid; no PHP in public/ but index.php');

        $this->step('health --security: the security standard', 'The security checks have no failures (warnings are allowed).');
        $audit = $this->command('server:health', ['servers' => [$this->alias], '--security' => true]);
        $this->expect(str_contains($audit, 'checks passed'), 'health --security should say how many checks passed');
    }

    /** Errors since the selftest started, one line each: laravel=, journal=, fpm=, nginx=, denied=. */
    public function logsScript(): string
    {
        $since = '@'.$this->started;

        return $this->inApp(<<<SH
        # Laravel's lines start [YYYY-MM-DD HH:MM:SS] (UTC): only those since this run started.
        since=\$(date -u -d '{$since}' '+[%Y-%m-%d %H:%M:%S]')
        recent() { awk -v s="\$since" 'substr(\$0, 1, 21) >= s'; }
        sudo -n cat storage/logs/*.log 2>/dev/null | recent | grep -E '\\.(ERROR|CRITICAL|ALERT|EMERGENCY):' | head -5 | cut -c1-300 | sed 's/^/laravel=/'
        sudo -n journalctl --since '{$since}' --no-pager -o cat -u caddy 2>/dev/null | grep -E '"level":"(error|fatal|panic)"' | head -5 | cut -c1-300 | sed 's/^/journal=/'
        sudo -n journalctl --since '{$since}' --no-pager -o cat -p err -u 'php*-fpm' -u nginx 2>/dev/null | grep -v '^-- ' | head -5 | cut -c1-300 | sed 's/^/journal=/'
        sudo -n sh -c 'cat /var/log/php*-fpm.log 2>/dev/null' | grep -E 'ERROR|ALERT|WARNING' | head -5 | cut -c1-300 | sed 's/^/fpm=/'
        sudo -n sh -c 'cat /var/log/nginx/error.log 2>/dev/null' | grep -E '\\[(error|crit|alert|emerg)\\]' | head -5 | cut -c1-300 | sed 's/^/nginx=/'
        sudo -n cat storage/logs/*.log 2>/dev/null | recent | grep -i 'permission denied' | head -5 | cut -c1-300 | sed 's/^/denied=/'
        sudo -n grep -rhi 'permission denied' /var/log/caddy /var/log/nginx 2>/dev/null | head -5 | cut -c1-300 | sed 's/^/denied=/'
        echo logs=done
        SH);
    }

    /** The app's files against the standard, one bad= line per problem. */
    public function filesScript(): string
    {
        $user = escapeshellarg($this->appUser());

        return $this->inApp(<<<SH
        sudo -n find . -xdev -user root 2>/dev/null | head -5 | sed 's/^/bad=owned by root: /'
        sudo -n find . -xdev -perm -o+w ! -type l 2>/dev/null | head -5 | sed 's/^/bad=writable by everyone: /'
        e=\$(sudo -n stat -c '%U %a' .env 2>/dev/null)
        case "\$e" in "") echo "bad=no .env";; *[0-9][0-9]0) ;; *) echo "bad=.env can be read by everyone (\$e)";; esac
        sudo -n find storage ! -group www-data 2>/dev/null | head -5 | sed 's/^/bad=not group www-data, so PHP or the app user can'"'"'t write it: /'
        sudo -n find storage -type d ! -perm -2070 2>/dev/null | head -5 | sed 's/^/bad=a storage folder without setgid and group rwx: /'
        sudo -n find storage -type f ! -perm -0060 2>/dev/null | head -5 | sed 's/^/bad=a storage file the group can'"'"'t read and write: /'
        sudo -n find bootstrap/cache ! -group www-data 2>/dev/null | head -5 | sed 's/^/bad=not group www-data: /'
        sudo -n find public -name '*.php' ! -path public/index.php 2>/dev/null | grep -v '^public/storage/' | head -5 | sed 's/^/bad=PHP in public\/ besides index.php: /'
        sudo -n find public -maxdepth 1 -name '.env*' 2>/dev/null | head -5 | sed 's/^/bad=an .env in public\/: /'
        t=\$(readlink public/storage 2>/dev/null)
        case "\$t" in *storage/app/public) ;; *) echo "bad=public/storage should link to storage/app/public (it's '\$t')";; esac
        sudo -n -u {$user} test -w storage/logs || echo "bad=the app user can't write storage/logs"
        sudo -n -u www-data test -w storage/framework/views || echo "bad=PHP can't write storage/framework/views"
        echo files=done
        SH);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** The TCP ports the type opens for anyone or this computer, from 'services'. @return list<int> */
    public static function expectedPorts(Server $server): array
    {
        $ports = [];
        foreach ((array) $server->setting('standards.services', []) as $service) {
            foreach (array_keys((array) config("server-kit.services.{$service}", [])) as $rule) {
                if (preg_match('#^(\d+)(/tcp)?$#', (string) $rule, $m)) {
                    $ports[] = (int) $m[1];
                }
            }
        }
        if (in_array('caddy', (array) $server->setting('standards.services', []), true) && $server->setting('app.http_redirect', false)) {
            $ports[] = 80;   // only to redirect to https
        }
        $ports = array_values(array_unique($ports));
        sort($ports);

        return $ports;
    }

    /** @return list<int> which of PORTS answer, from here */
    private function openPorts(): array
    {
        return array_values(array_filter(self::PORTS, fn (int $port) => self::connects($this->host, $port)));
    }

    private static function connects(string $host, int $port): bool
    {
        $socket = @fsockopen($host, $port, $errno, $error, 4);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    /** A Guzzle client for the test domain: TLS verified, no exceptions on 4xx/5xx. */
    private function http(?CookieJar $jar = null): Client
    {
        return new Client([
            'base_uri' => "https://{$this->domain}",
            'cookies' => $jar ?? false,
            'http_errors' => false,
            'timeout' => 900,
            'connect_timeout' => 15,
            'headers' => ['Accept' => 'application/json', 'User-Agent' => 'server-kit selftest'],
        ]);
    }

    /** @return array{0: Client, 1: string} a client with a session, and its CSRF token */
    private function session(): array
    {
        $client = $this->http(new CookieJar);
        $r = $client->get('/exercise/session');
        $token = (string) (json_decode((string) $r->getBody(), true)['token'] ?? '');
        $this->expect($r->getStatusCode() === 200 && $token !== '', "/exercise/session answered {$r->getStatusCode()}");

        return [$client, $token];
    }

    /** @return array{0: Client, 1: string} a logged-in client and its CSRF token */
    private function login(): array
    {
        [$client, $token] = $this->session();
        $r = $client->post('/exercise/login', ['headers' => ['X-CSRF-TOKEN' => $token], 'json' => ['email' => $this->email, 'password' => $this->password]]);
        $this->expect($r->getStatusCode() === 200, "logging in answered {$r->getStatusCode()}: ".substr((string) $r->getBody(), 0, 200));

        return [$client, (string) (json_decode((string) $r->getBody(), true)['token'] ?? $token)];
    }

    private function sha1Of(Client $client, string $url): ?string
    {
        $r = $client->get($url);

        return $r->getStatusCode() === 200 ? sha1((string) $r->getBody()) : null;
    }

    /** A file of random bytes, made once. */
    private function file(string $name, int $bytes): string
    {
        $file = "{$this->dir}/files/upload-{$name}.bin";
        if (! is_file($file) || filesize($file) !== $bytes) {
            @mkdir(dirname($file), 0700, true);
            $out = fopen($file, 'wb');
            for ($left = $bytes; $left > 0; $left -= 1048576) {
                fwrite($out, random_bytes(min(1048576, $left)));
            }
            fclose($out);
        }

        return $file;
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576).' MB' : round($bytes / 1024).' KB';
    }

    private function appUser(): string
    {
        return (string) $this->server()->setting('app.user', 'deploy');
    }

    /** A script run in the app's folder on the server. */
    private function inApp(string $script): string
    {
        $path = escapeshellarg(self::APP_PATH);

        return "cd {$path} || exit 1; [ -d current ] && cd current\n{$script}";
    }

    /** Run a script on the server as the login user; its output. */
    private function remote(string $script): string
    {
        $process = $this->ssh()->script($this->server(), $script, 120);
        $process->run();

        return $process->getOutput().$process->getErrorOutput();
    }

    private function reboot(): void
    {
        $this->sshAs($this->admin, 'sudo -n systemctl reboot');
        sleep(15);
        $deadline = time() + 240;
        while (! $this->sshAs($this->admin, 'true')->isSuccessful()) {
            $this->expect(time() < $deadline, 'the server did not come back within 4 minutes of the reboot');
            sleep(5);
        }
        sleep(20);   // let services finish starting
        $this->pass('back in '.(time() - $deadline + 240).'s');
    }

    private function server(): Server
    {
        return $this->laravel->make(ServerRepository::class)->find($this->alias);
    }

    private function part(string $what): void
    {
        $this->newLine();
        $this->line("<fg=cyan;options=bold>━━ {$what} ━━</>");
    }

    /** @param  string  $checks  what has to be true to pass: say only what the step really asserts */
    private function step(string $what, string $checks): void
    {
        $this->newLine();
        $this->line("<options=bold>▶ {$what}</>");
        $this->line("  <fg=gray>{$checks}</>");
    }

    private function pass(string $what): void
    {
        $this->line("  <fg=green>✓</> {$what}");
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

    /** Every check ok, except those the expected list names, which must be one of what it allows. */
    private function expectHealthy(array $results, string $when, bool $deployed = false): void
    {
        $expected = $deployed ? self::EXPECTED_AFTER_DEPLOY : self::EXPECTED_AFTER_SETUP;
        // Resumed: the earlier run's app is still there until this run deploys again, out of
        // date and with whatever it left: its checks may say anything but crash.
        if (! $deployed && $this->option('resume')) {
            $any = ['ok', 'warn', 'fail', 'skip'];
            $expected = array_merge($expected, array_fill_keys(self::APP_CHECKS, $any));
        }
        $yours = array_map(fn ($class) => $this->laravel->make($class)->name(), (array) config('server-kit.checks.add', []));
        $wrong = [];
        foreach ($results as $check => $result) {
            $allowed = $check === 'scheduler' ? ['excused'] : ($expected[$check] ?? ['ok']);
            if (! in_array($result['status'], $allowed, true)) {
                $wrong[] = "{$check}: {$result['status']} (expected ".implode(' or ', $allowed)."): {$result['message']}"
                    .(in_array($check, $yours, true) ? ' (your project\'s own check)' : '');
            }
        }
        $this->expect($wrong === [], "health {$when}:\n  ".implode("\n  ", $wrong));
    }

    /** The read-only key deploy gave the server, taken off the repository again (GitHub, with gh). */
    private function removeDeployKey(string $url): void
    {
        $repo = GitRemote::parse($url);
        $title = "server-kit: {$this->alias}";
        if ($repo === null || ! $repo->isGitHub()) {
            return;
        }
        $list = new Process(['gh', 'repo', 'deploy-key', 'list', '--repo', $repo->path, '--json', 'id,title']);
        try {
            $list->run();
        } catch (Throwable) {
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

    /** Run a server-kit command, show its output as it comes, and return it. $exit null: any exit code. */
    private function command(string $command, array $arguments, ?int $exit = 0): string
    {
        $tee = new TeeOutput($this->output);
        $code = Artisan::call($command, $arguments, $tee);
        $this->expect($exit === null || $code === $exit, "{$command} exited with {$code} (expected {$exit})");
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
