<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Dotenv\Dotenv;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\ConfigFile;
use PaulBonnette\ServerKit\Console\EnvFile;
use PaulBonnette\ServerKit\Console\MergeProjects;
use PaulBonnette\ServerKit\Console\SelftestCommand;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Checks\BackupAge;
use PaulBonnette\ServerKit\Health\Checks\OffsiteAge;
use PaulBonnette\ServerKit\Health\Checks\Preflight;
use PaulBonnette\ServerKit\Health\Checks\QueueWait;
use PaulBonnette\ServerKit\Health\Checks\RestoreTest;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Database;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

/**
 * The selftest changes a server for good, so what it refuses matters most:
 * production, and anything not brand-new, before it changes a thing.
 * (The run itself needs a real new server: composer server selftest.)
 */
class SelftestTest extends TestCase
{
    private static string $newServerSsh;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('server-kit.servers', [
            'production' => ['host' => '203.0.113.1', 'user' => 'deploy'],
            'web' => ['host' => '203.0.113.2', 'user' => 'deploy', 'tags' => 'web,production'],
            'used' => ['host' => 'localhost', 'user' => 'deploy', 'path' => sys_get_temp_dir()],
            'locked' => ['host' => 'unreachable.invalid', 'user' => 'deploy'],
            'new' => ['host' => '203.0.113.3', 'user' => 'deploy', 'path' => '/var/www/app'],
            'pi' => ['host' => '203.0.113.4', 'user' => 'deploy', 'type' => 'pi-python'],
        ]);
        $app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));
    }

    /** An ssh that answers the way a brand-new server does: nothing found. */
    private function newServerSsh(): void
    {
        self::$newServerSsh = sys_get_temp_dir().'/server-kit-new-server-ssh';
        file_put_contents(self::$newServerSsh, "#!/bin/sh\ncat >/dev/null\necho probe=done\n");
        chmod(self::$newServerSsh, 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], self::$newServerSsh));
    }

    public function test_never_on_a_server_called_or_tagged_production(): void
    {
        $this->artisan('server:selftest', ['server-name' => 'production'])
            ->expectsOutputToContain('production is marked production: the selftest never runs on it.')
            ->assertFailed();
        $this->artisan('server:selftest', ['server-name' => 'web'])
            ->expectsOutputToContain('web is marked production')
            ->assertFailed();
    }

    public function test_production_servers_are_not_offered(): void
    {
        $this->artisan('server:selftest')
            ->expectsOutputToContain('Not offered, marked production: production, web')
            ->expectsChoice('Which server? It must be brand-new: the selftest changes it for good.', 'locked', ['used', 'locked', 'new', 'pi'])
            ->expectsOutputToContain("root can't log in with your SSH key")
            ->assertFailed();
    }

    public function test_a_server_that_isnt_new_is_refused_before_anything_changes(): void
    {
        $this->artisan('server:selftest', ['server-name' => 'used'])
            ->expectsOutputToContain("used isn't a brand-new server: nothing was changed.")
            ->expectsOutputToContain('the app folder')
            ->expectsOutputToContain('rebuild it (Ubuntu 26.04, with your SSH key), then run it again')
            ->assertFailed();
        $this->assertDirectoryDoesNotExist(sys_get_temp_dir().'/server-kit-selftest-'.substr(sha1('localhost'), 0, 10), 'nothing left behind');

        $this->artisan('server:selftest', ['server-name' => 'locked'])
            ->expectsOutputToContain("root can't log in with your SSH key (server-kit's user command turns root login off, so it isn't new)")
            ->assertFailed();
    }

    /** A local git repository standing in for the test app, and DNS that says the domain points at the server. */
    private function makeTestApp(): string
    {
        $repo = sys_get_temp_dir().'/server-kit-fake-testapp-'.getmypid();
        if (! is_dir("{$repo}/.git")) {
            @mkdir($repo, 0777, true);
            exec('cd '.escapeshellarg($repo).' && git init -q -b main && git -c user.name=t -c user.email=t@t commit -q --allow-empty -m init');
        }
        Dns::$resolver = fn (string $name) => $name === 'test.example.com' ? ['203.0.113.3'] : ['198.51.100.7'];

        return $repo;
    }

    protected function tearDown(): void
    {
        Dns::$resolver = null;
        parent::tearDown();
    }

    public function test_a_new_server_still_needs_its_name_typed(): void
    {
        $this->newServerSsh();
        $app = $this->makeTestApp();

        $this->artisan('server:selftest', ['server-name' => 'new', '--app' => $app])
            ->expectsOutputToContain('new is brand-new')
            ->expectsQuestion('The test domain (its DNS must point at 203.0.113.3)', 'https://Test.Example.com/')
            ->expectsOutputToContain('test.example.com → 203.0.113.3')
            ->expectsOutputToContain('the test app, from')
            ->expectsOutputToContain('deploys the test app to')
            ->expectsQuestion('Type new to go on', 'yes')
            ->expectsOutputToContain('Not the name: nothing was changed.')
            ->assertFailed();

        $this->artisan('server:selftest', ['server-name' => 'new', '--no-interaction' => true])
            ->expectsOutputToContain("asks you to type the server's name")
            ->assertFailed();
    }

    public function test_the_domain_must_point_at_the_server_before_anything_changes(): void
    {
        $this->newServerSsh();
        $this->makeTestApp();

        $this->artisan('server:selftest', ['server-name' => 'new', '--domain' => 'elsewhere.example.com'])
            ->expectsOutputToContain('elsewhere.example.com points to 198.51.100.7, not new (203.0.113.3)')
            ->expectsOutputToContain('nothing was changed')
            ->assertFailed();

        $this->artisan('server:selftest', ['server-name' => 'new', '--domain' => 'not a domain'])
            ->expectsOutputToContain('needs a domain that points at the server')
            ->assertFailed();
    }

    public function test_a_test_app_it_cant_get_stops_it(): void
    {
        $this->newServerSsh();
        $this->makeTestApp();

        $this->artisan('server:selftest', ['server-name' => 'new', '--domain' => 'test.example.com', '--app' => '/nonexistent/repo'])
            ->expectsOutputToContain("Couldn't get the test app from /nonexistent/repo")
            ->assertFailed();
    }

    public function test_setup_takes_the_env_the_selftest_writes(): void
    {
        // Every connection fails: setup stops at its first one, after it has read what it needs from .env.
        $this->app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], '/bin/false'));
        $dir = sys_get_temp_dir().'/sk-selftest-env-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $env = SelftestCommand::testEnv($this->server(['host' => '203.0.113.3', 'user' => 'deploy']), [], 'test.example.com', SelftestCommand::TEST_APP);
        file_put_contents("{$dir}/.env", $env);
        $this->app->useEnvironmentPath($dir);
        config(['server-kit.servers' => ServerList::fromEnv(Dotenv::parse($env))]);

        // Without a terminal nothing is asked: a missing setting stops it.
        Artisan::call('server:setup', ['server-name' => 'web', '--yes' => true, '--no-interaction' => true]);
        $printed = Artisan::output();

        $this->assertStringNotContainsString('has no source', $printed);
    }

    public function test_domains_are_cleaned_up_or_refused(): void
    {
        $this->assertSame('test.example.com', SelftestCommand::host('https://Test.Example.com/admin'));
        $this->assertSame('test.example.com', SelftestCommand::host(' test.example.com/ '));
        $this->assertSame('', SelftestCommand::host('203.0.113.3'));
        $this->assertSame('', SelftestCommand::host('localhost'));
        $this->assertSame('', SelftestCommand::host('a b.com'));
    }

    public function test_the_ports_each_web_type_opens(): void
    {
        foreach (['laravel-caddy' => [22, 443], 'laravel-nginx' => [22, 443]] as $type => $expected) {
            $services = config("server-kit.types.{$type}.services");
            $ports = SelftestCommand::expectedPorts(new Server(name: 'x', host: '203.0.113.3', config: ['standards' => ['services' => $services]], type: $type));
            $this->assertSame($expected, $ports, $type);
        }
    }

    public function test_the_log_and_file_scripts_are_valid_bash(): void
    {
        $command = $this->app->make(SelftestCommand::class);
        $command->setLaravel($this->app);
        foreach (['alias' => 'new', 'started' => 1700000000] as $property => $value) {
            (new \ReflectionProperty($command, $property))->setValue($command, $value);
        }
        foreach ([$command->logsScript(), $command->filesScript()] as $script) {
            $file = tempnam(sys_get_temp_dir(), 'sk');
            file_put_contents($file, $script);
            exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
            unlink($file);
            $this->assertSame(0, $code, implode("\n", $out)."\n".$script);
        }
        $this->assertStringContainsString("--since '@1700000000'", $command->logsScript(), 'only errors from this run');
        $this->assertStringContainsString("cd '/var/www/server-kit-testapp'", $command->filesScript());
    }

    public function test_commands_write_the_env_laravel_points_at(): void
    {
        $this->app->useEnvironmentPath('/tmp/selftest-here');

        $this->assertSame('/tmp/selftest-here/.env', EnvFile::path($this->app));
    }

    public function test_a_passed_selftest_gives_your_known_hosts_the_new_key(): void
    {
        $dir = sys_get_temp_dir().'/server-kit-known-'.getmypid();
        @mkdir($dir);
        file_put_contents("{$dir}/mine", "203.0.113.3 ssh-ed25519 OLDKEY\n203.0.113.99 ssh-ed25519 OTHER\n");
        file_put_contents("{$dir}/known_hosts", "203.0.113.3 ssh-ed25519 NEWKEY\n");

        $command = $this->app->make(SelftestCommand::class);
        $command->setLaravel($this->app);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));
        foreach (['dir' => $dir, 'alias' => 'new', 'host' => '203.0.113.3', 'knownHosts' => "{$dir}/mine"] as $property => $value) {
            (new \ReflectionProperty($command, $property))->setValue($command, $value);
        }
        (new \ReflectionMethod($command, 'carryHostKey'))->invoke($command);

        $mine = (string) file_get_contents("{$dir}/mine");
        $this->assertStringNotContainsString('OLDKEY', $mine);
        $this->assertStringContainsString('203.0.113.3 ssh-ed25519 NEWKEY', $mine);
        $this->assertStringContainsString('OTHER', $mine, 'other servers stay');
        (new Process(['rm', '-rf', $dir]))->run();
    }

    public function test_resume_only_after_a_selftest_stopped_there(): void
    {
        (new Process(['rm', '-rf', sys_get_temp_dir().'/server-kit-selftest-'.substr(sha1('203.0.113.3'), 0, 10)]))->run();

        $this->artisan('server:selftest', ['server-name' => 'new', '--resume' => true])
            ->expectsOutputToContain('Nothing to resume')
            ->assertFailed();
    }

    public function test_selftest_only_runs_on_laravel_servers_so_far(): void
    {
        $this->artisan('server:selftest', ['server-name' => 'pi'])
            ->expectsOutputToContain("selftest doesn't test pi-python servers yet")
            ->assertFailed();
    }

    /** What the checks say of a server without an app, and of the test app, which makes no backups. */
    public function test_health_may_say_what_a_server_without_backups_or_an_app_gets(): void
    {
        $server = $this->server(['path' => '/var/www/server-kit-testapp']);
        $says = fn (Check $check, string $output) => $check->evaluate($server, new Output($output))->status->value;
        $before = SelftestCommand::EXPECTED_AFTER_SETUP;
        $after = SelftestCommand::EXPECTED_AFTER_DEPLOY;

        // What fails or warns and is excused comes back as excused; a check that passes would not.
        $shown = fn (Check $check, string $output) => isset(SelftestCommand::EXCUSED[$check->name()]) && in_array($says($check, $output), ['fail', 'warn'], true) ? 'excused' : $says($check, $output);
        foreach ([new BackupAge, new OffsiteAge, new RestoreTest] as $check) {
            $this->assertSame([$shown($check, '')], $before[$check->name()], $check->name());
            $this->assertSame($before[$check->name()], $after[$check->name()], 'a deploy makes no backups');
        }
        $this->assertSame([$says(new Preflight, 'NO-ENV=1')], $before['preflight']);
        $this->assertSame([$shown(new Preflight, "v_APP_ENV=production\nv_MAIL_MAILER=log\nmigrations=0")], $after['preflight']);
        $this->assertSame([$says(new QueueWait, 'NO-APP=yes')], $before['queue-wait']);
        foreach (['scheduler', 'queue', 'queue-wait', 'accounts'] as $check) {
            $this->assertArrayNotHasKey($check, $after, 'must simply pass');
        }
        $this->assertArrayNotHasKey('hardening', $before, 'setup must get this right on a new server');
    }

    /** Run from a folder that lists other projects' servers: the login goes where the server's lines are. */
    public function test_the_new_login_is_saved_in_the_env_that_lists_the_server(): void
    {
        $dir = sys_get_temp_dir().'/sk-carry-'.bin2hex(random_bytes(4));
        foreach (['here', 'shop', 'selftest'] as $folder) {
            mkdir("{$dir}/{$folder}", 0700, true);
        }
        $here = "SERVER_KIT_SSH_FROM=\nSERVER_KIT_PROJECTS={$dir}/shop\n";
        file_put_contents("{$dir}/here/.env", $here);
        file_put_contents("{$dir}/shop/.env", "SERVER_KIT_SSH_FROM=\nSERVER_KIT_1_ALIAS=test\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=203.0.113.3\nSERVER_KIT_1_USER=root\nSERVER_KIT_2_ALIAS=second\nSERVER_KIT_2_TYPE=laravel-caddy\nSERVER_KIT_2_HOST=203.0.113.3\nSERVER_KIT_2_USER=root\n");
        file_put_contents("{$dir}/selftest/.env", "SERVER_KIT_SSH_FROM=198.51.100.7\nSERVER_KIT_NTFY_TOPIC=a-topic\n");

        try {
            $this->app->useEnvironmentPath("{$dir}/here");
            $command = $this->app->make(SelftestCommand::class);
            $command->setLaravel($this->app);
            foreach (['dir' => "{$dir}/selftest", 'alias' => 'test', 'admin' => 'admin'] as $name => $value) {
                (new \ReflectionProperty($command, $name))->setValue($command, $value);
            }
            $server = $this->server(['host' => '203.0.113.3', 'home' => "{$dir}/shop"]);
            (new \ReflectionProperty($command, 'together'))->setValue($command, [$server, new Server(name: 'second', host: '203.0.113.3', config: ['home' => "{$dir}/shop"])]);
            (new \ReflectionMethod($command, 'carryBack'))->invoke($command, EnvFile::pathFor($this->app, $server));

            $this->assertSame($here, file_get_contents("{$dir}/here/.env"), 'the folder it ran from is left alone');
            $shop = (string) file_get_contents("{$dir}/shop/.env");
            $this->assertStringContainsString("SERVER_KIT_1_USER=admin\n", $shop);
            $this->assertStringContainsString("SERVER_KIT_2_USER=admin\n", $shop, 'another site on that server');
            $this->assertStringContainsString("SERVER_KIT_SSH_FROM=198.51.100.7\n", $shop);
            $this->assertStringContainsString("SERVER_KIT_NTFY_TOPIC=a-topic\n", $shop);
        } finally {
            (new Process(['rm', '-rf', $dir]))->run();
        }
        $this->assertStringNotContainsString('EnvFile::path($this->laravel)', (string) file_get_contents(dirname(__DIR__, 2).'/src/Console/SelftestCommand.php'), 'that is the folder it runs from');
    }

    /** @return array<string, Server> the first site and the ones the selftest adds beside it, as server-kit reads them */
    private function sites(string $database = 'sqlite'): array
    {
        $first = $this->server(['host' => '203.0.113.3', 'port' => 2200, 'database' => $database]);
        $env = str_replace('USER=root', 'USER=admin', SelftestCommand::testEnv($first, [], 'test.example.com', SelftestCommand::TEST_APP));
        $n = 1;
        foreach (SelftestCommand::SITES as $suffix => [$service, $port]) {
            $env .= SelftestCommand::siteEnv(++$n, $suffix, $service, $port, "/tmp/x/server-kit-testapp-{$suffix}", Dotenv::parse($env));
        }
        $this->assertNull(EnvFile::keyProblems($env, fn () => array_keys(SelftestCommand::EXCUSED)));
        $this->assertSame(count(SelftestCommand::EXCUSED), substr_count($env, 'SERVER_KIT_ALL_EXCUSE_'), 'once, for every site');

        return (new ServerRepository(['servers' => ServerList::fromEnv(Dotenv::parse($env))] + ConfigFile::standard()))->all();
    }

    public function test_the_sites_it_adds_can_share_the_server(): void
    {
        $sites = $this->sites();
        $this->assertSame(['web', 'webmysql', 'webpostgres'], array_keys($sites));
        $this->assertSame([null, 'mysql', 'postgresql'], array_values(array_map(Database::of(...), $sites)));
        $this->assertSame([443, 4430, 4431], array_values(array_map(Provision::sitePort(...), $sites)));
        $this->assertSame([SelftestCommand::APP_PATH, SelftestCommand::APP_PATH.'-mysql', SelftestCommand::APP_PATH.'-postgres'], array_values(array_map(fn (Server $s) => $s->path, $sites)));
        $this->assertCount(3, array_unique(array_map(fn (Server $s) => $s->database(), $sites)), 'a database each');
        foreach ($sites as $site) {
            $this->assertNull(Provision::hostProblem($site, $sites));
            $this->assertSame([2200, 'admin', '203.0.113.3'], [$site->port, $site->user, $site->host]);
            $this->assertSame([1, 'queue:work --queue=default,emails --sleep=3 --tries=3 --max-time=3600'], [Provision::queueWorkers($site), Provision::queueCommand($site)]);
            $this->assertContains((int) Provision::sitePort($site), SelftestCommand::PORTS, 'looked at from outside');
        }
        foreach ([3306, 5432, 33060] as $port) {
            $this->assertContains($port, SelftestCommand::PORTS, 'a database, never open');
        }
    }

    /** The database server is asked itself: an app that quietly fell back to SQLite must not pass. */
    public function test_it_asks_the_database_what_the_site_saved(): void
    {
        $dir = sys_get_temp_dir().'/sk-asked-'.bin2hex(random_bytes(4));
        mkdir("{$dir}/bin", 0700, true);
        mkdir("{$dir}/database");
        $stubs = [
            'sudo' => 'shift; if [ "$1" = -u ]; then shift 2; fi; exec "$@"',
            'mysql' => 'case "$5" in *version*) echo 8.4.1;; *users*) echo a@example.com;; *) echo "3 $3";; esac',
            'psql' => 'case "$5" in *version*) echo 18.1;; *users*) printf "a@example.com\\nb@example.com\\n";; *) echo "3 $3";; esac',
        ];
        foreach ($stubs as $name => $body) {
            file_put_contents("{$dir}/bin/{$name}", "#!/bin/bash\n{$body}\n");
            chmod("{$dir}/bin/{$name}", 0755);
        }
        $ask = function (string $connection) use ($dir): string {
            file_put_contents("{$dir}/.env", "APP_ENV=production\nDB_CONNECTION={$connection}\nDB_DATABASE=\"shop\"\n");
            $process = new Process(['bash', '-c', SelftestCommand::databaseScript()], $dir, ['PATH' => "{$dir}/bin:".getenv('PATH')]);
            $process->mustRun();

            return $process->getOutput();
        };
        try {
            $this->assertSame("connection=mysql\ndatabase=shop\nversion=8.4.1\nusers=a@example.com\ndocuments=3 shop\n", $ask('mysql'));
            $this->assertSame("connection=pgsql\ndatabase=shop\nversion=18.1\nusers=a@example.com,b@example.com\ndocuments=3 shop\n", $ask('pgsql'));
            file_put_contents("{$dir}/database/database.sqlite", 'x');
            $this->assertSame("connection=sqlite\ndatabase=shop\nsqlite=database/database.sqlite\n", $ask('sqlite'));
        } finally {
            (new Process(['rm', '-rf', $dir]))->run();
        }
    }

    /** Also when a step fails there: what is said and kept after it is about the first site again. */
    public function test_after_another_site_the_first_one_is_back(): void
    {
        $command = $this->app->make(SelftestCommand::class);
        $get = fn (string $name) => (new \ReflectionProperty($command, $name))->getValue($command);
        (new \ReflectionProperty($command, 'alias'))->setValue($command, 'web');
        (new \ReflectionProperty($command, 'domain'))->setValue($command, 'test.example.com');
        $address = fn () => (new \ReflectionMethod($command, 'site'))->invoke($command);
        $site = ['alias' => 'webmysql', 'path' => '/var/www/b', 'port' => 4430, 'email' => 'b@example.com', 'password' => 'x', 'uploads' => []];
        $seen = null;
        try {
            (new \ReflectionMethod($command, 'onSite'))->invokeArgs($command, [&$site, function () use ($get, $address, &$seen) {
                $seen = [$get('alias'), $get('path'), $address()];
                throw new \RuntimeException('a step failed');
            }]);
            $this->fail('the failure should be passed on');
        } catch (\RuntimeException $e) {
            $this->assertSame('a step failed', $e->getMessage());
        }
        $this->assertSame(['webmysql', '/var/www/b', 'https://test.example.com:4430'], $seen);
        $this->assertSame(['web', SelftestCommand::APP_PATH, 'https://test.example.com'], [$get('alias'), $get('path'), $address()]);
    }

    /** Several sites on one server log in as one user: after a rebuild, one edit puts them all back to root. */
    public function test_edit_changes_the_login_of_every_site_on_the_server(): void
    {
        $dir = sys_get_temp_dir().'/sk-edit-'.bin2hex(random_bytes(4));
        mkdir("{$dir}/here", 0700, true);
        mkdir("{$dir}/shop", 0700, true);
        $entry = fn (int $n, string $name, string $host) => "SERVER_KIT_{$n}_ALIAS={$name}\nSERVER_KIT_{$n}_TYPE=laravel-caddy\nSERVER_KIT_{$n}_HOST={$host}\nSERVER_KIT_{$n}_USER=admin\nSERVER_KIT_{$n}_SOURCE=git@github.com:you/{$name}.git\nSERVER_KIT_{$n}_URL=https://{$name}.example.com\n";
        file_put_contents("{$dir}/here/.env", $entry(1, 'web', '203.0.113.9')."\n".$entry(2, 'blog', '203.0.113.9')."\n".$entry(3, 'far', '203.0.113.10'));
        file_put_contents("{$dir}/shop/.env", $entry(1, 'shop', '203.0.113.9'));
        $this->app->useEnvironmentPath("{$dir}/here");
        $load = fn () => config(['server-kit.servers' => ServerList::fromEnv(Dotenv::parse((string) file_get_contents("{$dir}/here/.env")))
            + MergeProjects::entries("{$dir}/shop", (string) file_get_contents("{$dir}/shop/.env"))]);
        $users = function () use ($dir) {
            preg_match_all('/_USER=(.*)$/m', file_get_contents("{$dir}/here/.env").file_get_contents("{$dir}/shop/.env"), $m);

            return $m[1];
        };
        try {
            $load();
            // No: nothing changes, because entries that disagree would stop every command.
            $this->artisan('server:edit', ['--server' => 'web', '--user' => 'root'])
                ->expectsOutputToContain('web shares its server with blog and shop.')
                ->expectsConfirmation('Log in as root for those sites too?', 'no')
                ->expectsOutputToContain('Nothing changed')->assertSuccessful();
            $this->assertSame(['admin', 'admin', 'admin', 'admin'], $users());

            $this->artisan('server:edit', ['--server' => 'web', '--user' => 'root'])
                ->expectsConfirmation('Log in as root for those sites too?', 'yes')
                ->expectsOutputToContain('.env: web, blog and shop log in as root (one server)')->assertSuccessful();
            $this->assertSame(['root', 'root', 'admin', 'root'], $users(), 'also the one in another folder; not another server');
            $this->assertSame('root', $this->app->make(ServerRepository::class)->find('shop')?->user, 'known at once');

            $this->artisan('server:edit', ['--server' => 'far', '--user' => 'root'])
                ->expectsOutputToContain('user admin → root')->doesntExpectOutputToContain('one server')->assertSuccessful();

            // To another address: only the entry that moves.
            $this->artisan('server:edit', ['--server' => 'web', '--user' => 'admin', '--host' => '203.0.113.11'])->assertSuccessful();
            $this->assertSame(['admin', 'root', 'root', 'root'], $users());

            chmod("{$dir}/shop/.env", 0400);
            if (! is_writable("{$dir}/shop/.env")) {   // root may write anything
                $this->artisan('server:edit', ['--server' => 'blog', '--user' => 'admin', '--no-interaction' => true])->expectsOutputToContain('nothing was changed')->assertFailed();
                $this->assertSame(['admin', 'root', 'root', 'root'], $users());
            }
        } finally {
            (new Process(['rm', '-rf', $dir]))->run();
        }
    }
}
