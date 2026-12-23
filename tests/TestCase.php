<?php

namespace PaulBonnette\ServerKit\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\ServerKitServiceProvider;

abstract class TestCase extends Orchestra
{
    /** No real DNS in tests: every name points to the test server (203.0.113.9) unless a test says otherwise. */
    protected function setUp(): void
    {
        parent::setUp();
        Dns::$resolver = fn () => ['203.0.113.9'];
        putenv('XDG_CACHE_HOME='.sys_get_temp_dir().'/server-kit-test-cache-'.getmypid());   // check timings never land in the real ~/.cache
    }

    protected function tearDown(): void
    {
        Dns::$resolver = null;
        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [ServerKitServiceProvider::class];
    }

    /**
     * A server with the package's default config.
     *
     * @param  array<string, mixed>  $config  dot-notation keys that replace defaults ('standards.services': its type's)
     */
    protected function server(array $entry = [], array $config = []): Server
    {
        $base = require __DIR__.'/../config/server-kit.php';
        $type = $entry['type'] ?? 'laravel-caddy';
        foreach ($config as $key => $value) {
            // What a type says goes into the server's type; the rest is the general setting.
            match ($key) {
                'standards.services' => $base['types'][$type]['services'] = $value,
                default => data_set($base, $key, $value),
            };
        }
        $base['servers'] = ['web' => $entry + ['host' => '203.0.113.9', 'user' => 'deploy']];

        return (new ServerRepository($base))->find('web');
    }
}
