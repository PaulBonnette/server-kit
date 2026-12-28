<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\ConfigFile;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Checks\Services;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every standard type, the same tests. server-kit grows type by type
 * (laravel-caddy now; laravel-nginx and pi-python planned): a new type gets
 * all of these by being in the config, and supporting a planned one means
 * setting 'supported' => true and making what fails here pass.
 */
class TypesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function types(): array
    {
        $types = (require dirname(__DIR__, 2).'/config/server-kit.php')['types'];

        return array_combine(array_keys($types), array_map(fn ($t) => [$t], array_keys($types)));
    }

    /** @return array<string, array{string}> */
    public static function unsupportedTypes(): array
    {
        $types = (require dirname(__DIR__, 2).'/config/server-kit.php')['types'];

        $rows = array_filter(self::types(), fn ($row) => ! ($types[$row[0]]['supported'] ?? true));

        return $rows ?: ['every type is supported' => ['']];
    }

    protected function defineEnvironment($app): void
    {
        $servers = [];
        foreach (array_keys(self::types()) as $i => $type) {
            $servers["s{$i}"] = ['host' => 'localhost', 'user' => 'deploy', 'path' => '/tmp/no-such-app', 'type' => $type];
        }
        $app['config']->set('server-kit.servers', $servers);
        $app->bind(Ssh::class, fn () => new Ssh(['BatchMode' => 'yes'], __DIR__.'/../Fixtures/fake-ssh'));
    }

    private function serverOf(string $type): string
    {
        return 's'.array_search($type, array_keys(self::types()), true);
    }

    #[DataProvider('types')]
    public function test_the_type_says_everything_server_kit_needs(string $type): void
    {
        $standard = ConfigFile::standard();
        $def = $standard['types'][$type];

        $this->assertIsString($def['about'] ?? null, 'about');
        $this->assertIsBool($def['supported'] ?? null, 'supported');
        $this->assertContains($def['app'] ?? null, ['laravel', 'python', 'vault', null], 'app');
        $this->assertContains('ssh', $def['services'], 'every server is reached over SSH');
        $this->assertArrayHasKey($def['check_list'], $standard['check_lists'], 'check_list');
        foreach ($standard['check_lists'][$def['check_list']] as $class) {
            $this->assertTrue(class_exists($class) && is_subclass_of($class, Check::class), $class);
        }
    }

    #[DataProvider('types')]
    public function test_health_runs_every_check_of_the_type_without_crashing(string $type): void
    {
        Artisan::call('server:health', ['servers' => [$this->serverOf($type)], '--json' => true]);
        $report = json_decode(Artisan::output(), true)[0];

        $this->assertTrue($report['reachable'], $type);
        $this->assertNotEmpty($report['checks']);
        foreach ($report['checks'] as $check) {
            $this->assertStringNotContainsString('check crashed', $check['message'], "{$type}: {$check['check']}");
            $this->assertNotSame('no output from server', $check['message'], "{$type}: {$check['check']}");
        }
    }

    #[DataProvider('types')]
    public function test_the_firewall_opens_exactly_the_ports_of_the_types_services(string $type): void
    {
        $server = $this->app->make(ServerRepository::class)->find($this->serverOf($type));
        $standard = ConfigFile::standard();

        $expected = [];
        foreach ($standard['types'][$type]['services'] as $service) {
            foreach (array_keys((array) ($standard['services'][$service] ?? [])) as $port) {
                $expected[] = $service;
            }
        }
        $this->assertSame($expected, array_column((array) $server->setting('firewall.rules'), 'comment'));
    }

    #[DataProvider('types')]
    public function test_health_shows_the_checks_by_group_from_the_machine_up_to_the_website(string $type): void
    {
        $server = $this->app->make(ServerRepository::class)->find($this->serverOf($type));
        $groups = array_map(fn ($c) => $c->group(), $this->app->make(HealthRunner::class)->checksFor($server));
        $at = array_map(fn ($g) => array_search($g, Check::GROUPS, true), $groups);

        $this->assertNotContains(false, $at, 'every check is in one of the groups');
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, 'each group together, in order: '.implode(', ', array_unique($groups)));
        $names = array_map(fn ($c) => $c->name(), $this->app->make(HealthRunner::class)->checksFor($server));
        foreach (array_unique($groups) as $group) {
            $in = $abc = array_values(array_intersect_key($names, array_filter($groups, fn ($g) => $g === $group)));
            sort($abc, SORT_STRING);
            $this->assertSame($abc, $in, "{$group}: by name");
        }
        foreach (array_intersect(['dns', 'caddy', 'certificate', 'http', 'sitemap', 'broken-links', 'leaked-secrets'], $names) as $web) {
            $this->assertSame('website', $groups[array_search($web, $names, true)], $web);
        }
    }

    #[DataProvider('unsupportedTypes')]
    public function test_setup_and_deploy_refuse_a_type_that_isnt_supported_yet(string $type): void
    {
        if ($type === '') {
            $this->markTestSkipped('Every type is supported now.');
        }
        $name = $this->serverOf($type);

        $this->artisan('server:setup', ['server-name' => $name, '--yes' => true])
            ->expectsOutputToContain("server-kit doesn't support {$type} yet")
            ->assertFailed();
        $this->artisan('server:deploy', ['server-name' => $name])
            ->expectsOutputToContain("server-kit doesn't support {$type} yet")
            ->assertFailed();
    }

    public function test_at_least_one_type_is_supported(): void
    {
        $this->assertContains(true, array_column(ConfigFile::standard()['types'], 'supported'));
    }

    public function test_a_type_can_start_from_another(): void
    {
        $config = ConfigFile::standard();
        $config['types']['worker'] = ['like' => 'laravel-caddy', 'about' => 'queue workers', 'services' => ['ssh', 'cron']];
        $config['servers'] = ['w' => ['host' => '203.0.113.9', 'user' => 'deploy', 'type' => 'worker']];
        $repo = new ServerRepository($config);
        $server = $repo->find('w');

        $this->assertSame('laravel', $server->app, "from 'like'");
        $this->assertTrue($server->supported, "from 'like'");
        $this->assertSame(['ssh', 'cron'], $server->setting('standards.services'), 'its own');
        $this->assertSame('queue workers', $repo->type('worker')['about']);

        $config['types']['a'] = ['like' => 'b'];
        $config['types']['b'] = ['like' => 'a'];
        $this->expectExceptionMessage('goes round in a circle');
        (new ServerRepository($config))->type('a');
    }

    public function test_checks_are_added_for_every_type_and_none_can_be_skipped(): void
    {
        $config = ConfigFile::standard();
        $config['checks'] = ['skip' => ['sitemap', 'disk'], 'add' => [ProjectCheck::class]];
        $config['servers'] = [];
        foreach (array_keys(self::types()) as $i => $type) {
            $config['servers'][$type] = ['host' => '203.0.113.'.(10 + $i), 'user' => 'deploy', 'type' => $type];   // each its own machine
        }
        $repo = new ServerRepository($config);
        $runner = $this->app->make(HealthRunner::class);

        foreach (array_keys(self::types()) as $type) {
            $names = array_map(fn ($c) => $c->name(), $runner->checksFor($repo->find($type)));
            $this->assertContains('disk', $names, "{$type}: the old skip setting hides nothing");
            $this->assertContains('project-check', $names, $type);
        }
    }

    public function test_an_old_type_name_in_env_says_its_new_one(): void
    {
        $config = ConfigFile::standard();
        $config['servers'] = ['web' => ['host' => '203.0.113.9', 'user' => 'deploy', 'type' => 'laravel-website']];

        $this->expectExceptionMessage("type 'laravel-website', which is now called 'laravel-caddy': change it in .env.");
        (new ServerRepository($config))->find('web');
    }
}

/** A project's own check, for 'checks' => ['add' => [...]]. */
final class ProjectCheck extends Check
{
    public function name(): string
    {
        return 'project-check';
    }

    public function category(): string
    {
        return 'app';
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        return Result::ok('fine');
    }

    public function test_pi_python_opens_nothing_but_ssh_and_pi_python_http_adds_port_80_for_the_local_network(): void
    {
        $repo = $this->app->make(ServerRepository::class);
        $plain = $repo->find($this->serverOf('pi-python'));
        $http = $repo->find($this->serverOf('pi-python-http'));

        $this->assertSame(['ssh'], array_column((array) $plain->setting('firewall.rules'), 'comment'));
        $this->assertSame(['ssh', 'http'], array_column((array) $http->setting('firewall.rules'), 'comment'));

        $rule = collect((array) $http->setting('firewall.rules'))->firstWhere('comment', 'http');
        $this->assertSame('80/tcp', $rule['port'].'/'.$rule['proto']);
        $this->assertNotContains('0.0.0.0/0', (array) $rule['from'], 'plain HTTP is never open to the internet');
        $this->assertContains('192.168.0.0/16', (array) $rule['from']);

        // "http" opens a port: it is no systemd unit, so health doesn't look for one
        $this->assertSame(['ssh', 'cron'], Services::units($http));
        $this->assertSame('http', $http->setting('standards.services')[1]);
    }
}
