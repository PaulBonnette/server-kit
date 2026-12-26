<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\ConfigFile;
use PaulBonnette\ServerKit\ConfigMerge;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\ServerKitServiceProvider;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;

class ConfigMergeTest extends TestCase
{
    public function test_keyed_arrays_merge_and_lists_replace(): void
    {
        $defaults = [
            'standards' => ['php' => ['version' => '8.4', 'extensions' => ['a', 'b', 'c']], 'services' => ['nginx', 'cron']],
            'checks' => ['laravel' => ['X', 'Y'], 'python' => ['Z']],
            'services' => ['ssh' => ['22/tcp' => 'admin']],
        ];
        $project = [
            'standards' => ['php' => ['extensions' => ['a']]],
            'checks' => ['laravel' => ['X'], 'skip' => ['node']],
            'services' => ['web' => ['8080/tcp' => 'any']],
        ];

        $merged = ConfigMerge::merge($defaults, $project);

        $this->assertSame('8.4', $merged['standards']['php']['version'], 'kept default');
        $this->assertSame(['a'], $merged['standards']['php']['extensions'], 'list replaced, not merged by index');
        $this->assertSame(['nginx', 'cron'], $merged['standards']['services']);
        $this->assertSame(['X'], $merged['checks']['laravel']);
        $this->assertSame(['Z'], $merged['checks']['python'], 'other list kept');
        $this->assertSame(['ssh' => ['22/tcp' => 'admin'], 'web' => ['8080/tcp' => 'any']], $merged['services'], 'keyed: both kept');
    }

    public function test_a_setting_the_project_file_lacks_gets_its_standard_value(): void
    {
        $this->app['config']->set('server-kit', ['app' => ['queue_workers' => 3]]);
        (new ServerKitServiceProvider($this->app))->register();

        $this->assertNotEmpty(config('server-kit.check_lists.laravel'));
        $this->assertSame(['add' => []], config('server-kit.checks'));
        $this->assertSame(['ssh', 'caddy', 'php*-fpm', 'cron'], config('server-kit.types.laravel-caddy.services'));
        $this->assertSame(3, config('server-kit.app.queue_workers'));
        $this->assertSame('deploy', config('server-kit.app.user'));
    }

    public function test_the_written_file_changes_nothing_until_you_do(): void
    {
        $project = require ConfigFile::stubPath();

        $this->assertSame([], $project, 'every line is a comment');
        $this->assertNull(ConfigFile::notice($project));
        $this->assertSame([], ConfigFile::compare($project));
        $this->assertSame(ConfigFile::standard(), ConfigMerge::merge(ConfigFile::standard(), $project));
    }

    public function test_the_type_list_in_the_written_file_matches_the_standard(): void
    {
        // The short file lists the standard types in a comment: it must say what the package has.
        $text = ConfigFile::text();
        foreach (ConfigFile::standard()['types'] as $name => $type) {
            $support = ($type['supported'] ?? true) ? 'supported' : 'not yet supported';
            $this->assertMatchesRegularExpression('/^\s*\|\s+'.preg_quote($name, '/').'\s+'.preg_quote($support, '/').'\s+'.preg_quote($type['about'], '/').'$/m', $text, $name);
        }
        foreach (array_keys(ConfigFile::standard()['services']) as $service) {
            $this->assertMatchesRegularExpression('/^\s*\|\s+'.preg_quote($service, '/').'\s+\d/m', $text, "service {$service}");
        }
    }

    public function test_compare_shows_what_the_file_changes(): void
    {
        $lines = ConfigFile::compare([
            'app' => ['queue_workers' => 2, 'user' => 'deploy'],
            'types' => ['worker' => ['like' => 'laravel-caddy']],
            'checks' => ['add' => ['X']],
        ]);

        $this->assertSame([
            '~ app.queue_workers: 2, the standard 0',
            "= app.user: 'deploy' (the same as the standard)",
            '+ types.worker: {"like":"laravel-caddy"} (yours only)',
            '~ checks.add: ["X"], the standard []',
        ], $lines);
    }

    public function test_no_setting_hides_a_check(): void
    {
        $said = ConfigFile::leftovers([
            'security' => ['fail2ban' => false, 'unattended_upgrades' => true, 'min_keys' => 0],
            'app' => ['scheduler' => false, 'http_path' => null, 'certificate_min_days' => null, 'dns_check' => false],
            'standards' => ['composer' => false],
            'restore_test_days' => 0,
        ]);
        foreach (['fail2ban', 'auto-updates', 'access', 'scheduler', 'composer', 'http', 'certificate', 'restore-test'] as $i => $check) {
            $this->assertStringEndsWith("composer server excuse --check={$check}", $said[$i]);
        }
        $this->assertCount(8, $said, 'dns_check stays, for deploy');
        $this->assertSame([], ConfigFile::leftovers(['app' => ['http_path' => '/health', 'certificate_min_days' => 7], 'restore_test_days' => 90]));

        // Whatever a project's file says, each of them runs.
        $config = ConfigFile::standard();
        $config['security'] = ['fail2ban' => false, 'unattended_upgrades' => false, 'min_keys' => 0] + $config['security'];
        $config['app'] = ['sitemap_package' => false, 'scheduler' => false, 'http_path' => null, 'certificate_min_days' => null, 'dns_check' => false] + $config['app'];
        $config['standards']['composer'] = false;
        $config['restore_test_days'] = 0;
        $config['servers'] = ['web' => ['host' => '203.0.113.9', 'user' => 'admin', 'type' => 'laravel-caddy', 'url' => 'https://example.com', 'source' => 'git@github.com:you/shop.git']];
        $server = (new ServerRepository($config))->find('web');
        $names = array_map(fn ($c) => $c->name(), $this->app->make(HealthRunner::class)->checksFor($server));
        $this->assertSame([], array_diff(['fail2ban', 'auto-updates', 'access', 'scheduler', 'composer', 'http', 'certificate', 'restore-test', 'dns', 'sitemap-job', 'sitemap'], $names));
    }

    public function test_renamed_and_removed_settings_are_pointed_out(): void
    {
        $this->assertSame([], ConfigFile::leftovers(ConfigFile::standard()));

        $old = [
            'written' => ['config-version' => 6],
            'types' => ['laravel-website' => ['checks' => 'laravel', 'os' => ['ubuntu 26.04']]],
            'checks' => ['laravel' => ['X'], 'skip' => ['node']],
            'app' => ['sitemap_package' => false],
            'services' => ['coturn' => ['3478' => 'any']],
        ];
        $this->assertSame([
            'written: config files have no version any more: delete it',
            'types.laravel-website: renamed laravel-caddy',
            "types.laravel-website.checks: a type names its check list with 'check_list'",
            'types.laravel-website.os: server-kit needs Ubuntu 26.04 or later, or Debian 13 or later: nothing to configure',
            "checks.laravel: the check lists stay in server-kit: add yours with 'checks' => ['add' => [...]]",
            'checks.skip: removed, every check runs: when one may fail on a server, say why with composer server excuse',
            'app.sitemap_package: removed: when a site makes its own sitemap, say so with composer server excuse --check=sitemap-job',
            'services.coturn: coturn was removed: setup no longer installs it',
        ], ConfigFile::leftovers($old));
        $this->assertStringStartsWith("config/server-kit.php uses settings server-kit renamed or removed:\n  - written", (string) ConfigFile::notice($old));
    }
}
