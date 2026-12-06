<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\ConfigMerge;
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
            'checks' => ['laravel' => ['X']],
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
        (new \PaulBonnette\ServerKit\ServerKitServiceProvider($this->app))->register();

        $this->assertNotEmpty(config('server-kit.checks.laravel'));
        $this->assertSame(['ssh', 'caddy', 'php*-fpm', 'cron'], config('server-kit.types.laravel-website.services'));
        $this->assertSame(3, config('server-kit.app.queue_workers'));
        $this->assertSame('deploy', config('server-kit.app.user'));
    }

    public function test_the_written_file_is_the_standard_one_stamped(): void
    {
        $text = \PaulBonnette\ServerKit\ConfigFile::text('2026-12-05');
        $file = tempnam(sys_get_temp_dir(), 'sk').'.php';
        file_put_contents($file, $text);
        $config = require $file;

        $this->assertSame('2026-12-05', $config['written']['on']);
        $this->assertSame(\PaulBonnette\ServerKit\ConfigFile::VERSION, $config['written']['config-version']);
        $this->assertSame(['laravel-website', 'pi-sensor'], array_keys($config['types']));
        $this->assertNull(\PaulBonnette\ServerKit\ConfigFile::notice($config), 'current: nothing to say');
        $this->assertSame([], \PaulBonnette\ServerKit\ConfigFile::compare($config));

        // Stamping again replaces the stamp.
        $again = \PaulBonnette\ServerKit\ConfigFile::stamp($text, '2027-01-01');
        $this->assertSame(1, substr_count($again, "'written' =>"));
        $this->assertStringContainsString("'on' => '2027-01-01'", $again);
        unlink($file);
    }

    public function test_an_older_file_is_noticed_and_compared(): void
    {
        $config = \PaulBonnette\ServerKit\ConfigFile::standard();
        $config['written'] = ['config-version' => 0, 'by' => 'dev-main abc1234', 'on' => '2026-01-01'];
        $config['types']['laravel-website']['services'][] = 'redis-server';
        $config['types']['laravel-website']['checks'] = 'python';
        unset($config['types']['pi-sensor']);
        $config['types']['mine'] = ['app' => null];

        $v = \PaulBonnette\ServerKit\ConfigFile::VERSION;
        $this->assertSame("config/server-kit.php should be upgraded from version 0 (published 2026-01-01) to current version {$v}.\n"
            ."  See the changes:  composer server config --compare\n"
            ."  Take version {$v}:   composer server config --force           (yours is kept as config/server-kit.old.php)\n"
            .'  Keep yours:       composer server config --update-written  (after copying what you want from --compare)', \PaulBonnette\ServerKit\ConfigFile::notice($config));
        $lines = \PaulBonnette\ServerKit\ConfigFile::compare($config);
        $this->assertContains('~ types.laravel-website.services: yours also has redis-server', $lines);
        $this->assertContains("~ types.laravel-website.checks: yours 'python', the standard 'laravel'", $lines);
        $this->assertStringStartsWith('+ types.pi-sensor: new in the standard', implode("\n", array_filter($lines, fn ($l) => str_contains($l, 'pi-sensor'))));
        $this->assertContains('  types.mine: yours only', $lines);

        // A file that doesn't say its version: version 0.
        $this->assertStringStartsWith("config/server-kit.php should be upgraded from version 0 to current version ".\PaulBonnette\ServerKit\ConfigFile::VERSION.".\n", (string) \PaulBonnette\ServerKit\ConfigFile::notice(['types' => []]));
    }

    public function test_the_config_version_is_raised_when_the_standard_changes(): void
    {
        $print = \PaulBonnette\ServerKit\ConfigFile::fingerprint(\PaulBonnette\ServerKit\ConfigFile::standard());
        $this->assertSame(\PaulBonnette\ServerKit\ConfigFile::FINGERPRINT, $print,
            "The standard types, services or checks changed: raise ConfigFile::VERSION, say what changed in ConfigFile::CHANGES, and set ConfigFile::FINGERPRINT to '{$print}'.");
        $this->assertArrayHasKey(\PaulBonnette\ServerKit\ConfigFile::VERSION, \PaulBonnette\ServerKit\ConfigFile::CHANGES);
    }

    public function test_settings_server_kit_removed_are_pointed_out(): void
    {
        $config = \PaulBonnette\ServerKit\ConfigFile::standard();
        $this->assertSame([], \PaulBonnette\ServerKit\ConfigFile::leftovers($config));

        $config['services']['coturn'] = ['3478' => 'any'];
        $config['coturn'] = ['realm' => null];
        $config['checks']['laravel'][] = 'PaulBonnette\\ServerKit\\Health\\Checks\\Coturn';
        $config['types']['laravel-website']['os'] = ['ubuntu 26.04'];
        $config['types']['pi-sensor']['os'] = ['debian 13'];
        $this->assertSame([
            'services.coturn (removed in config version 4)',
            "'coturn' settings (removed in config version 4)",
            'Checks\\Coturn::class in checks.laravel (removed in config version 4)',
            "'os' in types.laravel-website, types.pi-sensor (removed in config version 5)",
        ], \PaulBonnette\ServerKit\ConfigFile::leftovers($config));

        // Marked current but still has them: health says so.
        $config['written'] = ['config-version' => \PaulBonnette\ServerKit\ConfigFile::VERSION];
        $this->assertStringStartsWith("config/server-kit.php still has settings server-kit removed: delete them.\n  - services.coturn", (string) \PaulBonnette\ServerKit\ConfigFile::notice($config));
    }
}
