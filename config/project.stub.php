<?php

/*
|--------------------------------------------------------------------------
| server-kit: this project's settings
|--------------------------------------------------------------------------
|
| Only what this project changes goes here. Everything else comes from the
| package defaults, which are documented in
| vendor/paulbonnette/server-kit/config/server-kit.php, so new versions of
| the package bring their new defaults with them.
|
| Keyed settings merge key by key; lists (firewall rules, PHP extensions,
| services, ...) replace the default list as a whole.
|
| Servers come from .env: SERVER_KIT_1_ALIAS, SERVER_KIT_1_HOST, ...
|
*/

return [

    // SSH is allowed only from SERVER_KIT_SSH_FROM in .env (the 'admin' source).
    // 'firewall' => [
    //     'sources' => ['office' => ['203.0.113.10']],
    //     'rules' => [
    //         ['port' => 22,  'proto' => 'tcp', 'from' => ['admin', 'office'], 'comment' => 'SSH'],
    //         ['port' => 80,  'proto' => 'tcp', 'from' => ['any']],
    //         ['port' => 443, 'proto' => 'tcp', 'from' => ['any']],
    //     ],
    // ],

    // 'backups' => ['path' => '/var/backups/myapp', 'max_age' => '26 hours'],

    // Per server, by name (dot notation):
    'overrides' => [
        // 'production' => ['app.queue_workers' => 2],
    ],
];
