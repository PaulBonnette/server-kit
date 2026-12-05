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
            'roles' => ['laravel' => ['X', 'Y'], 'python' => ['Z']],
            'overrides' => [],
        ];
        $project = [
            'standards' => ['php' => ['extensions' => ['a']]],
            'roles' => ['laravel' => ['X']],
            'overrides' => ['web' => ['app.queue_workers' => 2]],
        ];

        $merged = ConfigMerge::merge($defaults, $project);

        $this->assertSame('8.4', $merged['standards']['php']['version'], 'kept default');
        $this->assertSame(['a'], $merged['standards']['php']['extensions'], 'list replaced, not merged by index');
        $this->assertSame(['nginx', 'cron'], $merged['standards']['services']);
        $this->assertSame(['X'], $merged['roles']['laravel']);
        $this->assertSame(['Z'], $merged['roles']['python'], 'other role kept');
        $this->assertSame(['web' => ['app.queue_workers' => 2]], $merged['overrides']);
    }

    public function test_a_small_project_config_still_gets_every_default(): void
    {
        $this->app['config']->set('server-kit', ['overrides' => ['web' => ['app.queue_workers' => 3]]]);
        (new \PaulBonnette\ServerKit\ServerKitServiceProvider($this->app))->register();

        $this->assertNotEmpty(config('server-kit.roles.laravel'));
        $this->assertSame(['caddy', 'php*-fpm', 'cron'], config('server-kit.standards.services'));
        $this->assertSame(3, config('server-kit.overrides.web')['app.queue_workers']);
    }

    public function test_the_published_stub_is_valid(): void
    {
        $stub = require __DIR__.'/../../config/project.stub.php';
        $this->assertIsArray($stub);
        $this->assertArrayHasKey('overrides', $stub);
    }
}
