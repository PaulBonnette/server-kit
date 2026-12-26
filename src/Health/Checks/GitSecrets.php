<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Deploy\GitIgnore;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Part of leaked-secrets. Looks at this computer, not the server: .env and its copies (vim's .env.swp, nano's .env.save...) stay out of the
 * project's git. Says when the GitHub project leaks credentials: one that was pushed, even if deleted since, and holds
 * a secret this computer's .env still uses, and whether the project is private. Fails when one is tracked (deploy
 * keeps .gitignore complete). Shows names of settings, never values.
 */
class GitSecrets extends Check
{
    public function name(): string
    {
        return 'git-secrets';
    }

    public function category(): string
    {
        return 'security';
    }

    public function group(): string
    {
        return 'app';
    }

    public function applies(Server $server): bool
    {
        return GitIgnore::of($server) !== null;
    }

    public function advice(Server $server): ?string
    {
        return 'Remove it from git, and change every password and key in it';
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
        if ($pushed !== []) {
            $remote = $git->remote();
            $public = $git->isPublic();
            $where = 'on '.($remote?->isGitHub() ? 'GitHub' : 'your git remote').' ('.($remote->path ?? 'origin').', '.match ($public) {
                true => 'PUBLIC: anyone can read it',
                false => 'private',
                null => 'couldn\'t tell whether it is private',
            }.'): ';
            $used = $git->stillUsed(true);
            $close = $public === true ? "Make it private now: https://github.com/{$remote?->path}/settings (at the bottom, under Danger Zone)\n" : '';
            if ($used !== []) {
                $message = $where.self::list($used);
                $results[] = ($public === true ? Result::fail($message, $pushed) : Result::warn($message, $pushed))
                    ->withHint($close.'Change '.(count($used) === 1 ? 'it' : 'them').' everywhere it is used. Deleting the file isn\'t enough: git keeps every old version.');
            } elseif ($public === true) {
                $results[] = Result::warn($where.implode(', ', $pushed).' in its history', $pushed)
                    ->withHint($close.'Change any secret in them that a server still uses; this computer\'s .env has none of them.');
            }
        }
        $tracked = $git->tracked();
        if ($tracked !== []) {
            $names = implode(' ', array_map('escapeshellarg', $tracked));
            $results[] = Result::fail('still in git: '.implode(', ', $tracked), $tracked)
                ->withHint("Remove it from git (your file stays), commit and push: cd {$git->dir()} && git rm --cached {$names}");
        }
        $local = $pushed === [] ? $git->stillUsed() : [];
        if ($local !== []) {
            $results[] = Result::warn('committed on this computer, not pushed: '.self::list($local), array_keys($local))
                ->withHint('Take that commit out before you push, or change the secrets.');
        }

        return Result::worst($results, '.env and its copies stay out of git');
    }

    /** @param  array<string, string>  $used  setting => file */
    private static function list(array $used): string
    {
        $files = [];
        foreach ($used as $key => $file) {
            $files[$file][] = $key;
        }

        return implode(', ', array_map(fn ($file, $keys) => $file.', with '.implode(', ', $keys).' still in use', array_keys($files), $files));
    }
}
