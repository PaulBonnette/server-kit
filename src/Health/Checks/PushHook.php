<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Deploy\GitRemote;
use PaulBonnette\ServerKit\Deploy\PrePushHook;
use PaulBonnette\ServerKit\Deploy\Source;
use PaulBonnette\ServerKit\Deploy\Standards;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Servers\Server;
use Symfony\Component\Process\Process;

/** Looks at this computer, not the server: does git push in the app's project check the code first? */
class PushHook extends Check
{
    public function name(): string
    {
        return 'push-hook';
    }

    public function category(): string
    {
        return 'laravel';
    }

    public function applies(Server $server): bool
    {
        return Standards::from(fn (string $key, mixed $default) => $server->setting($key, $default))->any()
            && file_exists($this->project($server).'/.git')
            && (new PrePushHook($this->project($server)))->canRun()
            && self::deploys($server, $this->project($server));
    }

    /** Does this server get the code of the project in $folder? Not when it comes from a folder or another repository. */
    public static function deploys(Server $server, string $folder): bool
    {
        $source = Source::of($server);
        if (! $source->isGit()) {
            return $source->isOrigin();
        }
        $git = new Process(['git', 'config', '--get', 'remote.origin.url'], $folder);
        $origin = $git->run() === 0 ? GitRemote::parse($git->getOutput()) : null;

        return $origin !== null && $origin->name() === $source->remote()?->name();
    }

    public function advice(Server $server): ?string
    {
        return 'Run: composer server hooks install';
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        // The folder is named: it may be another one than where this command was run.
        $install = 'cd '.$this->project($server).' && composer server hooks install';

        return match ((new PrePushHook($this->project($server)))->state()) {
            PrePushHook::INSTALLED => Result::ok('git push checks the code first, on this computer'),
            PrePushHook::OTHER => Result::warn('Your pre-push hook doesn\'t run the checks')->withHint("See the line to add: {$install}"),
            default => Result::warn('git push doesn\'t check the code on this computer')->withHint("Run: {$install}"),
        };
    }

    private function project(Server $server): string
    {
        return (string) ($server->setting('home', '') ?: Project::path());
    }
}
