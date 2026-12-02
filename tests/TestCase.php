<?php

namespace PaulBonnette\ServerKit\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\ServerKitServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [ServerKitServiceProvider::class];
    }

    /**
     * A server with the package's default config.
     *
     * @param  array<string, mixed>  $config  dot-notation keys that replace defaults
     */
    protected function server(array $entry = [], array $config = []): Server
    {
        $base = require __DIR__.'/../config/server-kit.php';
        foreach ($config as $key => $value) {
            data_set($base, $key, $value);
        }
        $base['servers'] = ['web' => $entry + ['host' => '203.0.113.9', 'user' => 'deploy']];

        return (new ServerRepository($base))->find('web');
    }
}
