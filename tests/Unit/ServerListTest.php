<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Dotenv\Dotenv;
use PaulBonnette\ServerKit\Console\EnvFile;
use PaulBonnette\ServerKit\Console\SelftestCommand;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;

class ServerListTest extends TestCase
{
    public function test_a_mistake_in_env_is_told_and_not_taken_for_no_servers(): void
    {
        foreach (['projects_problem', 'env_problem'] as $key) {
            config(['server-kit.servers' => [], 'server-kit.projects_problem' => null, 'server-kit.env_problem' => null, "server-kit.{$key}" => "~/pi/.env has names that need fixing: {$key}"]);
            foreach (['server:health', 'server:list', 'server:setup', 'server:add'] as $command) {
                // In a terminal: any question here would fail the test.
                $this->artisan($command)->expectsOutputToContain("names that need fixing: {$key}")
                    ->doesntExpectOutputToContain('No servers yet')->assertFailed();
            }
        }
    }

    public function test_reads_numbered_env_entries_in_order(): void
    {
        $servers = ServerList::fromEnv([
            'SERVER_KIT_2_ALIAS' => 'pi',
            'SERVER_KIT_2_HOST' => '192.168.1.40', 'SERVER_KIT_2_USER' => 'deploy',
            'SERVER_KIT_2_TYPE' => 'pi-python',
            'SERVER_KIT_1_ALIAS' => 'production',
            'SERVER_KIT_1_HOST' => '"203.0.113.9"', 'SERVER_KIT_1_USER' => 'deploy',
            'SERVER_KIT_1_USER' => 'deploy',
            'SERVER_KIT_1_TAGS' => 'web, production',
            'SERVER_KIT_3_ALIAS' => 'nohostisignored',
            'SERVER_KIT_1_UNKNOWN' => 'ignored',
            'OTHER' => 'ignored',
        ]);

        $this->assertSame(['production', 'pi'], array_keys($servers));
        $this->assertSame('203.0.113.9', $servers['production']['host']);
        $this->assertSame('pi-python', $servers['pi']['type']);
        $this->assertArrayNotHasKey('unknown', $servers['production']);
    }

    public function test_the_old_name_key_still_names_the_server(): void
    {
        $env = [
            'SERVER_KIT_1_NAME' => 'production', 'SERVER_KIT_1_HOST' => '203.0.113.9', 'SERVER_KIT_1_USER' => 'deploy',
            'SERVER_KIT_2_NAME' => 'old', 'SERVER_KIT_2_ALIAS' => 'test', 'SERVER_KIT_2_HOST' => '203.0.113.10', 'SERVER_KIT_2_USER' => 'deploy', 'SERVER_KIT_2_TYPE' => 'laravel-caddy',
        ];
        $servers = ServerList::fromEnv($env);

        $this->assertSame(['production', 'test'], array_keys($servers), 'NAME names it; ALIAS wins when both are there');
        $this->assertArrayNotHasKey('name', $servers['production']);
        $this->assertSame([1 => 'production'], ServerList::oldNames($env));
        $this->assertSame([1 => 'production'], ServerList::untyped($env));
        $this->assertTrue(SelftestCommand::isProduction(new Server('production', '203.0.113.9')), 'so the selftest still refuses it');

        $file = "SERVER_KIT_1_NAME=production\nSERVER_KIT_1_HOST=203.0.113.9\n\nSERVER_KIT_2_NAME=old\nSERVER_KIT_2_ALIAS=test\nSERVER_KIT_2_HOST=203.0.113.10\n";
        $this->assertSame(1, EnvFile::serverIndex($file, 'production'));
        $written = (string) EnvFile::setServerUser($file, 'production', 'admin');
        $this->assertStringContainsString("SERVER_KIT_1_ALIAS=production\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=admin", $written, 'renamed ALIAS when .env is next written');
        $this->assertStringContainsString('SERVER_KIT_2_NAME=old', $written, 'left alone where an ALIAS is there already');
    }

    public function test_alias_rules_and_database_names(): void
    {
        foreach (['production', 'test', 'web2', str_repeat('a', 27)] as $good) {
            $this->assertNull(Server::aliasProblem($good), $good);
        }
        foreach (['', 'web-2', 'web_2', '2web', 'Prod', 'sensor.pi', 'all', str_repeat('a', 28)] as $bad) {
            $this->assertNotNull(Server::aliasProblem($bad), $bad);
        }

        $server = $this->server(config: [], entry: []);
        $this->assertSame('web', $server->database());
        $this->assertSame('web_user', $server->databaseUser());
        $this->assertNull($server->setting('app.database_password'));
        $withPassword = ($this->repo(['servers' => ['web' => ['host' => 'a', 'user' => 'deploy', 'db_password' => 'correct-horse-battery']]]))->find('web');
        $this->assertSame('correct-horse-battery', $withPassword->setting('app.database_password'));
    }

    public function test_only_server_kit_names_are_read(): void
    {
        $servers = ServerList::fromEnv([
            'LSK_1_NAME' => 'old',
            'LSK_1_HOST' => '203.0.113.1',
            'SERVER_KIT_SSH' => '/usr/bin/ssh',  // not a server entry
        ]);

        $this->assertSame([], $servers);
    }

    public function test_select_by_name_tag_and_all(): void
    {
        $repo = $this->repo([
            'servers' => [
                'web-1' => ['host' => 'a', 'user' => 'deploy', 'tags' => 'web,production'],
                'web-2' => ['host' => 'b', 'user' => 'deploy', 'tags' => ['web', 'staging']],
                'pi' => ['host' => 'c', 'user' => 'deploy', 'type' => 'pi-python'],
            ],
        ]);

        $this->assertSame(['web-1', 'web-2', 'pi'], array_keys($repo->select()));
        $this->assertSame(['web-1', 'web-2', 'pi'], array_keys($repo->select(['all'])));
        $this->assertSame(['web-1', 'web-2'], array_keys($repo->select(['web'])));
        $this->assertSame(['web-2'], array_keys($repo->select(['web'], ['staging'])));
        $this->assertSame(['pi', 'web-1'], array_keys($repo->select(['pi', 'web-1'])));

        $this->expectException(\InvalidArgumentException::class);
        $repo->select(['nope']);
    }

    public function test_the_firewall_follows_the_services(): void
    {
        $repo = $this->repo([
            'servers' => [
                'web' => ['host' => 'a', 'user' => 'deploy'],
                'pi' => ['host' => 'b', 'user' => 'deploy', 'type' => 'pi-python'],
                'sensor' => ['host' => 'c', 'user' => 'deploy', 'type' => 'office'],
            ],
            'firewall' => ['sources' => ['lan' => ['192.168.1.0/24']]],
            'types' => ['office' => ['app' => 'python', 'services' => ['ssh', 'dashboard', 'other'], 'user' => 'pi', 'jobs' => ['push.service' => '15 minutes']]],
            'services' => ['dashboard' => ['8080/tcp' => 'lan'], 'other' => ['8080/tcp' => 'any', '9000' => ['lan', '10.0.0.1']]],
        ]);
        $rules = fn (string $name) => array_map(fn ($r) => "{$r['port']}/{$r['proto']} ".implode('+', $r['from']).' '.$r['comment'], $repo->find($name)->setting('firewall.rules'));

        $this->assertSame(['22/tcp admin ssh', '443/tcp any caddy'], $rules('web'));
        $this->assertSame(['22/tcp admin ssh'], $rules('pi'), 'nothing listens but SSH');
        // The first service to open a port has it.
        $this->assertSame(['22/tcp admin ssh', '8080/tcp lan dashboard', '9000/any lan+10.0.0.1 other'], $rules('sensor'));

        $sensor = $repo->find('sensor');
        $this->assertSame('pi', $sensor->setting('security.user'));
        $this->assertSame(['push.service' => '15 minutes'], $sensor->setting('jobs'));
    }

    public function test_ssh_from_addresses(): void
    {
        $this->assertSame(['203.0.113.7', '10.0.0.0/8'], ServerList::addresses(' 203.0.113.7, 10.0.0.0/8 ,,203.0.113.7'));
        $this->assertSame([], ServerList::addresses(null));
        $this->assertSame([], ServerList::addresses(''));

        // The package default: SSH only from the 'admin' source, which is empty until set.
        $defaults = require __DIR__.'/../../config/server-kit.php';
        $this->assertSame(['22/tcp' => 'admin'], $defaults['services']['ssh']);
        foreach ($defaults['types'] as $type) {
            $this->assertContains('ssh', $type['services']);
        }
        $this->assertFalse($defaults['firewall']['ssh_from_anywhere']);

        // SERVER_KIT_n_SSH_FROM replaces the admin source for that server only.
        $servers = ServerList::fromEnv([
            'SERVER_KIT_1_ALIAS' => 'web', 'SERVER_KIT_1_HOST' => 'a', 'SERVER_KIT_1_USER' => 'deploy', 'SERVER_KIT_1_SSH_FROM' => '198.51.100.1, 198.51.100.2',
            'SERVER_KIT_2_ALIAS' => 'pi', 'SERVER_KIT_2_HOST' => 'b', 'SERVER_KIT_2_USER' => 'deploy',
        ]);
        $this->assertSame('198.51.100.1, 198.51.100.2', $servers['web']['ssh_from']);

        $repo = $this->repo(['servers' => $servers, 'firewall' => ['sources' => ['admin' => ['203.0.113.7']]]]);
        $this->assertSame(['198.51.100.1', '198.51.100.2'], $repo->find('web')->setting('firewall.sources.admin'));
        $this->assertSame(['203.0.113.7'], $repo->find('pi')->setting('firewall.sources.admin'));
    }

    public function test_queue_workers_and_queues_per_server_from_env(): void
    {
        $servers = ServerList::fromEnv([
            'SERVER_KIT_1_ALIAS' => 'web', 'SERVER_KIT_1_HOST' => 'a', 'SERVER_KIT_1_USER' => 'deploy', 'SERVER_KIT_1_QUEUE_WORKERS' => '2', 'SERVER_KIT_1_QUEUES' => ' high, default ,emails',
            'SERVER_KIT_2_ALIAS' => 'test', 'SERVER_KIT_2_HOST' => 'b', 'SERVER_KIT_2_USER' => 'deploy',
        ]);
        $repo = $this->repo(['servers' => $servers, 'app' => ['queue_workers' => 0, 'queues' => null]]);
        $web = $repo->find('web');
        $this->assertSame(2, (int) $web->setting('app.queue_workers'));
        $this->assertSame('high,default,emails', $web->setting('app.queues'));
        $this->assertSame(0, (int) $repo->find('test')->setting('app.queue_workers'), 'only for that server');
        $this->assertNull($repo->find('test')->setting('app.queues'));

        $zero = $this->repo(['servers' => ['w' => ['host' => 'a', 'user' => 'deploy', 'queue_workers' => '0']], 'app' => ['queue_workers' => 3]]);
        $this->assertSame(0, (int) $zero->find('w')->setting('app.queue_workers'), '0 turns them off for that server');

        foreach ([['queue_workers' => 'two'], ['queue_workers' => '-1'], ['queues' => 'high;rm -rf /']] as $bad) {
            try {
                $this->repo(['servers' => ['w' => ['host' => 'a', 'user' => 'deploy'] + $bad]])->find('w');
                $this->fail('accepted '.json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("Server 'w'", $e->getMessage());
            }
        }
    }

    public function test_the_type_says_the_app_and_defaults_to_laravel_website(): void
    {
        $repo = $this->repo(['servers' => ['sensor' => ['host' => 'a', 'user' => 'deploy', 'type' => 'pi-python'], 'web' => ['host' => 'b', 'user' => 'deploy']]]);

        $this->assertSame('python', $repo->find('sensor')->app);
        $this->assertSame('laravel-caddy', $repo->find('web')->type);
        $this->assertSame('laravel', $repo->find('web')->app);
        $this->expectExceptionMessage("type 'pi', which isn't a type");
        $this->repo(['servers' => ['old' => ['host' => 'c', 'user' => 'deploy', 'type' => 'pi']]])->find('old');
    }

    /** A repository with the package's standard types and services, like a real project. */
    private function repo(array $config): ServerRepository
    {
        $defaults = require __DIR__.'/../../config/server-kit.php';

        $config['types'] = ($config['types'] ?? []) + $defaults['types'];
        $config['services'] = ($config['services'] ?? []) + $defaults['services'];

        return new ServerRepository($config);
    }

    public function test_addresses_may_carry_labels(): void
    {
        $this->assertSame(['203.0.113.7', '192.168.1.0/24'], ServerList::addresses('home=203.0.113.7, lan=192.168.1.0/24'));
        $this->assertSame(['home=203.0.113.7', '10.0.0.5'], ServerList::entries('home=203.0.113.7, 10.0.0.5'));

        [$updated] = EnvFile::addSshFrom("SERVER_KIT_SSH_FROM=home=203.0.113.7\n", 'web', '192.168.1.0/24', 'lan');
        $this->assertStringContainsString('SERVER_KIT_SSH_FROM=home=203.0.113.7,lan=192.168.1.0/24', $updated);

        [$again] = EnvFile::addSshFrom($updated, 'web', '203.0.113.7');
        $this->assertStringContainsString('SERVER_KIT_SSH_FROM=home=203.0.113.7,lan=192.168.1.0/24', $again);
    }

    public function test_comments_after_values_are_kept_and_never_read_as_values(): void
    {
        $env = EnvFile::tidy("SERVER_KIT_SSH_FROM=198.51.100.25   # home\n"
            ."SERVER_KIT_1_ALIAS=production   # the live one\n"
            ."SERVER_KIT_1_HOST=example.com\n"
            ."SERVER_KIT_1_USER=root# first login\n"
            ."SERVER_KIT_1_PASSWORD=\"a # b\"   # quoted\n");

        $this->assertSame(1, EnvFile::serverIndex($env, 'production'));

        [$env, $key] = EnvFile::addSshFrom($env, 'production', '203.0.113.9');
        $this->assertSame('SERVER_KIT_SSH_FROM', $key);
        $this->assertSame('198.51.100.25,203.0.113.9', Dotenv::parse($env)['SERVER_KIT_SSH_FROM']);
        $this->assertStringContainsString("SERVER_KIT_SSH_FROM=198.51.100.25,203.0.113.9   # home\n", $env);

        // the examples written above an empty setting stay when an address is added, and are never read as one
        [$fresh] = EnvFile::addSshFrom('', 'web', '192.0.2.1');
        $this->assertStringContainsString(EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=192.0.2.1\n", $fresh);
        $this->assertSame('192.0.2.1', Dotenv::parse($fresh)['SERVER_KIT_SSH_FROM']);

        $env = EnvFile::setServerUser($env, 'production', 'admin');
        $this->assertStringContainsString("SERVER_KIT_1_USER=admin # first login\n", $env);

        $env = EnvFile::setServerValue($env, 'production', 'PASSWORD', '');
        $this->assertStringContainsString("SERVER_KIT_1_PASSWORD=   # quoted\n", $env);

        // an empty HOST with a comment is a free block, not a server at "# fill in"
        [, $n] = EnvFile::addServer("SERVER_KIT_1_ALIAS=\nSERVER_KIT_1_HOST=   # fill in\n", ['ALIAS' => 'web', 'HOST' => 'example.org']);
        $this->assertSame(1, $n);
    }

    /** A Laravel server and a Pi one, every line commented: read and edited as if there were no comments. */
    public function test_laravel_and_pi_servers_work_with_a_comment_on_every_line(): void
    {
        $lines = [
            'SERVER_KIT_SSH_FROM=198.51.100.25',
            'SERVER_KIT_1_ALIAS=shop', 'SERVER_KIT_1_TYPE=laravel-caddy', 'SERVER_KIT_1_HOST=203.0.113.10', 'SERVER_KIT_1_USER=root',
            'SERVER_KIT_1_SOURCE=git@github.com:you/shop.git', 'SERVER_KIT_1_URL=https://example.com:4430',
            'SERVER_KIT_2_ALIAS=sensors', 'SERVER_KIT_2_TYPE=pi-python-http', 'SERVER_KIT_2_HOST=192.0.2.20', 'SERVER_KIT_2_USER=admin',
            'SERVER_KIT_2_SOURCE=git@github.com:you/pi-sensor.git', 'SERVER_KIT_2_URL=pi.local:80', 'SERVER_KIT_2_INTERFACES=i2c,spi', 'SERVER_KIT_2_APT_INSTALL=GPIO',
        ];
        $plain = implode("\n", $lines)."\n";
        $commented = implode("\n", array_map(fn (string $line) => "{$line}   # note: a=b, c", $lines))."\n";

        $expected = ServerList::fromEnv(Dotenv::parse($plain));
        $this->assertSame(['shop', 'sensors'], array_keys($expected));
        $this->assertSame($expected, ServerList::fromEnv(Dotenv::parse($commented)));

        foreach (['shop' => 1, 'sensors' => 2] as $alias => $n) {
            $this->assertSame($n, EnvFile::serverIndex($commented, $alias));
            $env = EnvFile::setServerValue($commented, $alias, 'BRANCH', 'live');
            $env = EnvFile::setServerUser($env, $alias, 'deployer');
            [$env] = EnvFile::addSshFrom($env, $alias, '203.0.113.9');

            $values = Dotenv::parse($env);
            $this->assertSame('live', $values["SERVER_KIT_{$n}_BRANCH"]);
            $this->assertSame('deployer', $values["SERVER_KIT_{$n}_USER"]);
            $this->assertSame('198.51.100.25,203.0.113.9', $values['SERVER_KIT_SSH_FROM']);
            $this->assertSame(count($lines), substr_count($env, '# note: a=b, c'), 'no comment is lost');
        }
    }

    public function test_a_name_used_twice_or_not_in_capitals_is_told_with_its_lines_and_no_value(): void
    {
        $env = "APP_NAME=Ops\nSERVER_KIT_2_URL=shop.example.com\n# SERVER_KIT_2_URL=old\nSERVER_KIT_1_HOST=203.0.113.9\nserver_kit_1_user=admin\nSERVER_KIT_2_URL=shop.example.com:80\nDB_PASSWORD=hunter2\nDB_PASSWORD=hunter3\n";
        $message = (string) EnvFile::keyProblems($env);

        $this->assertStringContainsString('SERVER_KIT_2_URL is on lines 2 and 6', $message);
        $this->assertStringContainsString('DB_PASSWORD is on lines 7 and 8', $message);
        $this->assertStringContainsString('server_kit_1_user (line 5) is not in capitals: write it as SERVER_KIT_1_USER', $message);
        $this->assertStringNotContainsString('hunter', $message);
        $this->assertStringNotContainsString('# SERVER_KIT_2_URL', $message, 'a commented line is not a second one');

        $this->assertNull(EnvFile::keyProblems("A=1\n# note\n\nB=2\nexport C=3\n"));
        // the same name in another case counts as the same
        $this->assertStringContainsString('SERVER_KIT_1_URL is on lines 1 and 2', (string) EnvFile::keyProblems("SERVER_KIT_1_URL=a\nServer_Kit_1_Url=b\n"));

        // and every command that reads servers stops with it
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_KIT_2_URL is on lines 2 and 6');
        (new ServerRepository(['env_problem' => $message]))->all();
    }

    public function test_a_name_server_kit_does_not_have_is_told_before_anything_runs(): void
    {
        $checks = fn () => ['sitemap', 'login-alerts', 'leaked-secrets'];
        $said = fn (string $env) => (string) EnvFile::keyProblems($env, $checks);
        foreach ([
            'SERVER_KIT_1_EXCUSED_SITEMAP' => ' (line 1) is not a server-kit name. Did you mean SERVER_KIT_1_EXCUSE_SITEMAP?',
            'SERVER_KIT_1_EXCUSED_SITEMAP_UNTIL' => ' (line 1) is not a server-kit name. Did you mean SERVER_KIT_1_EXCUSE_SITEMAP_UNTIL?',
            'SERVER_KIT_ALL_EXCUSED_SITEMAP_AS' => ' (line 1) is not a server-kit name. Did you mean SERVER_KIT_ALL_EXCUSE_SITEMAP_AS?',
            'SERVER_KIT_2_EXCUSE_SITEMPA' => ' (line 1): there is no check called sitempa. Did you mean SERVER_KIT_2_EXCUSE_SITEMAP?',
            'SERVER_KIT_2_EXCUSE_NOTHING_SINCE' => ' (line 1): there is no check called nothing. The checks: leaked-secrets, login-alerts, sitemap.',
            'SERVER_KIT_2_ROLE' => ' (line 1) was removed: SERVER_KIT_2_TYPE says what the server is. Delete this line.',
            'SERVER_KIT_1_HOTS' => ' (line 1) is not a server-kit name. Did you mean SERVER_KIT_1_HOST?',
            'SERVER_KIT_12_BRANHC' => ' Did you mean SERVER_KIT_12_BRANCH?',
            'SERVER_KIT_HOST' => ' Did you mean SERVER_KIT_1_HOST?',
            'SERVER_KIT_NTFY_TOPICS' => ' Did you mean SERVER_KIT_NTFY_TOPIC?',
            'SERVER_KIT_1_PASSWORD' => ' After SERVER_KIT_1_ comes one of: ALIAS, HOST,',
            'SERVER_KIT_WHATEVER' => ' It is one of: SERVER_KIT_SSH_FROM,',
            'SERVER_KIT_ALL_BRANCHES' => ' SERVER_KIT_ALL_ is only for excuses',
            'SERVER_KIT_1_EXCUSE' => ' is not a server-kit name.',
            'SERVER_KIT_1_EXCUSE_LOGIN-ALERTS' => ' Did you mean SERVER_KIT_1_EXCUSE_LOGIN_ALERTS?',
        ] as $name => $message) {
            $this->assertStringContainsString($name.(str_starts_with($message, ' (') ? $message : ''), $said("{$name}=hunter2\n"));
            $this->assertStringContainsString($message, $said("{$name}=hunter2\n"));
            $this->assertStringNotContainsString('hunter2', $said("{$name}=hunter2\n"));
        }

        $right = "SERVER_KIT_OTHER_APP_IS_A_COMMENT\n# SERVER_KIT_1_HOTS=x\nMY_SERVER_KIT_THING=1\n";
        foreach (ServerList::KEYS as $key) {
            $right .= "SERVER_KIT_3_{$key}=x\n";
        }
        foreach (ServerList::SHARED as $key) {
            $right .= "SERVER_KIT_{$key}=x\n";
        }
        foreach (['', '_AS', '_SINCE', '_UNTIL'] as $part) {
            $right .= "SERVER_KIT_3_EXCUSE_LOGIN_ALERTS{$part}=x\nSERVER_KIT_ALL_EXCUSE_SITEMAP{$part}=x\n";
        }
        $this->assertSame('', $said($right));

        // The names of the checks are only asked for when there is an excuse.
        $this->assertNull(EnvFile::keyProblems("SERVER_KIT_1_HOST=x\n", fn () => $this->fail('asked')));
    }

    public function test_every_name_the_docs_show_is_one(): void
    {
        $names = EnvFile::checkNames();
        $this->assertContains('sitemap', $names);
        $wrong = [];
        foreach (['README.md', 'docs/REFERENCE.md', 'TESTING.md', 'config/server-kit.php', 'resources/stubs/server-kit.php', 'src/Console/SkillCommand.php'] as $file) {
            preg_match_all('/SERVER_KIT_(?:n|\d+|ALL|[A-Z])[A-Z0-9_]*[A-Z0-9](?![A-Za-z_*{])/', (string) file_get_contents(dirname(__DIR__, 2)."/{$file}"), $m);
            // Two typing errors shown as such, and what a project's own test commands are given.
            foreach (array_diff(array_unique($m[0]), ['SERVER_KIT_1_BRANHC', 'SERVER_KIT_1_EXCUSE_SITEMPA', 'SERVER_KIT_COMMIT']) as $name) {
                $problem = EnvFile::keyProblems(str_replace('_KIT_n_', '_KIT_1_', $name).'=x', fn () => $names);
                $wrong = [...$wrong, ...($problem === null ? [] : ["{$file}: {$problem}"])];
            }
        }
        $this->assertSame([], $wrong);
    }

    /** A Laravel app's own .env is read by Laravel itself. */
    public function test_laravel_reads_commented_values_right(): void
    {
        $this->assertSame(
            ['PORT' => '80', 'NAME' => 'Lab # 2', 'EMPTY' => '', 'TEXT' => 'two'],
            Dotenv::parse("PORT=80   # web\nNAME=\"Lab # 2\"   # quoted\nEMPTY=   # nothing\nTEXT=two # words\n"),
        );
    }
}
