<?php

namespace PaulBonnette\ServerKit\Console;

use Dotenv\Dotenv;
use Illuminate\Contracts\Foundation\Application;
use PaulBonnette\ServerKit\Servers\ServerList;

/**
 * A folder listed in SERVER_KIT_PROJECTS that can't run server-kit itself (not Laravel, or without the
 * package): the command runs here with that folder's .env. Its servers are read from it and changes are
 * written to it; a setting for every server that it doesn't have comes from here.
 */
final class HomeFolder
{
    public static function use(Application $app, string $folder): void
    {
        $env = "{$folder}/.env";
        $values = Dotenv::parse(is_readable($env) ? (string) file_get_contents($env) : '');

        config(['server-kit.servers' => ServerList::fromEnv($values)]);
        if (($from = ServerList::addresses($values['SERVER_KIT_SSH_FROM'] ?? '')) !== []) {
            config(['server-kit.firewall.sources.admin' => $from]);
        }
        if (($values['SERVER_KIT_NTFY_TOPIC'] ?? '') !== '') {
            config(['server-kit.alerts.topic' => $values['SERVER_KIT_NTFY_TOPIC']]);
        }
        if (is_file("{$folder}/artisan")) {
            config(['server-kit.project' => $folder]);
        }
        $app->useEnvironmentPath($folder);
    }
}
