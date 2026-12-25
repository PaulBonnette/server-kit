<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Deploy\GitIgnore;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Looks at this computer, not the server: .env and its copies (vim's .env.swp, nano's .env.save...) stay out of the
 * project's git. Says when the GitHub project leaks credentials: one that was pushed, even if deleted since, and holds
 * a secret this computer's .env still uses, and whether the project is private. Fails when one is tracked; warns when
 * .gitignore would let one in. Shows names of settings, never values.
 */
class GitSecrets extends Check
{
    public function name(): string { return 'git-secrets'; }

    public function category(): string { return 'security'; }

    public function group(): string { return 'app'; }

    public function applies(Server $server): bool
    {
        return GitIgnore::of($server) !== null;
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server fix {$server->name} --check=git-secrets";
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $git = GitIgnore::of($server);
        if ($git === null) {
            return Result::skip('the project isn\'t on this computer');
        }
        $results = [];
        $pushed = $git->pushed();
        $old = false;
        if ($pushed !== []) {
            $remote = $git->remote();
            $project = $remote === null ? 'your project\'s origin' : 'your '.($remote->isGitHub() ? 'GitHub ' : '')."project {$remote->path}";
            $public = $git->isPublic();
            $who = match ($public) {
                true => 'It is PUBLIC: anyone can read them',
                false => 'It is private: only people you gave access can read them',
                null => 'Couldn\'t tell whether it is private: check that',
            };
            $used = $git->stillUsed(true);
            $close = $public === true ? "Make it private now: https://github.com/{$remote?->path}/settings (at the bottom, under Danger Zone)\n" : '';
            if ($used !== []) {
                $message = "{$project} leaks credentials that are still in use: ".self::list($used).". {$who}";
                $results[] = ($public === true ? Result::fail($message, $pushed) : Result::warn($message, $pushed))
                    ->withHint($close.'Change '.(count($used) === 1 ? 'it' : 'them').' everywhere it is used. Deleting the file isn\'t enough: git keeps every old version.');
            } elseif ($public === true) {
                $results[] = Result::warn("{$project} has old copies of .env in its history: ".implode(', ', $pushed).". {$who}", $pushed)
                    ->withHint($close.'Change any secret in them that a server still uses; this computer\'s .env has none of them.');
            } else {
                $old = true;
            }
        }
        $tracked = $git->tracked();
        if ($tracked !== []) {
            $names = implode(' ', array_map('escapeshellarg', $tracked));
            $results[] = Result::fail('git still has '.implode(', ', $tracked).', with the secrets in it', $tracked)
                ->withHint("Remove it from git (your file stays), commit and push: cd {$git->dir()} && git rm --cached {$names}");
        }
        $local = $pushed === [] ? $git->stillUsed() : [];
        if ($local !== []) {
            $results[] = Result::warn('committed on this computer, not pushed: '.self::list($local).', still in use', array_keys($local))
                ->withHint('Take that commit out before you push, or change the secrets.');
        }
        $missing = $git->missing();
        if ($missing !== []) {
            $results[] = Result::warn('.gitignore lets copies of .env into git: '.implode(', ', $missing), $missing)
                ->withHint("Run: composer server fix {$server->name} --check=git-secrets");
        }

        return Result::worst($results, '.env and its copies stay out of git'.($old ? '; old copies in its history hold nothing this computer\'s .env still uses' : ''));
    }

    /** @param  array<string, string>  $used  setting => file */
    private static function list(array $used): string
    {
        return implode(', ', array_map(fn ($key, $file) => "{$key} (in {$file})", array_keys($used), $used));
    }
}
