<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** The app's .env has the right APP_ENV and APP_DEBUG. Only those two lines are read. */
class AppEnvironment extends Check
{
    public function name(): string { return 'app-env'; }

    public function category(): string { return 'laravel'; }

    public function applies(Server $server): bool
    {
        return $server->path !== null;
    }

    public function command(Server $server): ?string
    {
        $path = self::arg($server->path);

        return <<<SH
        d={$path}; [ -d "\$d/current" ] && d="\$d/current"
        if [ ! -d "\$d" ]; then echo "NO-DIR=\$d"; exit 0; fi
        # .env belongs to the app user and may not be readable by the login user.
        if ! asroot test -r "\$d/.env"; then echo "NO-ENV=\$d/.env"; exit 0; fi
        asroot grep -E '^(APP_ENV|APP_DEBUG)=' "\$d/.env"
        echo "MODE=\$(asroot stat -c %a "\$d/.env")"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        if (isset($p['NO-DIR'])) {
            return Result::fail("app folder {$p['NO-DIR']} does not exist");
        }
        if (isset($p['NO-ENV'])) {
            return Result::fail("{$p['NO-ENV']} is missing or not readable")
                ->withHint("composer server deploy --server={$server->name}  (makes it the first time)");
        }

        $env = trim($p['APP_ENV'] ?? '', '"\'');
        $debug = strtolower(trim($p['APP_DEBUG'] ?? 'false', '"\''));
        $problems = [];

        $expect = $server->setting('app.expect_env');
        if ($expect && $env !== $expect) {
            $problems[] = Result::fail("APP_ENV is '{$env}' (expected '{$expect}')");
        }
        if ($server->setting('app.debug_must_be_off', true) && in_array($debug, ['true', '1', 'on', 'yes'], true)) {
            $problems[] = Result::fail('APP_DEBUG is on: error pages show secrets');
        }

        // .env holds the app key and passwords: the app user and www-data only.
        $mode = $p['MODE'] ?? '';
        if ($mode !== '' && (int) substr($mode, -1) !== 0) {
            $problems[] = Result::fail(".env can be read by every user on the server (mode {$mode})")
                ->withHint("composer server run --server={$server->name} -- sudo chmod 640 {$server->path}/.env");
        }

        return Result::worst($problems, "APP_ENV={$env}, APP_DEBUG={$debug}");
    }
}
