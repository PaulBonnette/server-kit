<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Deploy\PrePushHook;
use PaulBonnette\ServerKit\Deploy\Standards;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\Server;

/** Looks at this computer, not the server: does git push in the app's project check the code first? */
class PushHook extends Check
{
    public function name(): string { return 'push-hook'; }

    public function category(): string { return 'laravel'; }

    public function applies(Server $server): bool
    {
        return Standards::from(fn (string $key, mixed $default) => $server->setting($key, $default))->any()
            && file_exists($this->project($server).'/.git');
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        return match ((new PrePushHook($this->project($server)))->state()) {
            PrePushHook::INSTALLED => Result::ok('git push checks the code first, on this computer'),
            PrePushHook::OTHER => Result::warn('Your pre-push hook doesn\'t run the checks')->withHint('See the line to add: composer server hooks install'),
            default => Result::warn('git push doesn\'t check the code on this computer')->withHint('Run: composer server hooks install'),
        };
    }

    private function project(Server $server): string
    {
        return (string) ($server->setting('home', '') ?: Project::path());
    }
}
