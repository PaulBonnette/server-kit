<?php

namespace PaulBonnette\ServerKit\Deploy;

/**
 * What must never be pushed: .env or a copy of it, in any commit on its way out (deleted in a later one, it would
 * still be in the history), and a .gitignore that lets one in. Nothing has leaked yet at this point.
 */
final class PushGuard
{
    /**
     * @param  string|null  $remote  the remote's name; null or an address: any remote
     * @param  bool  $gitignore  also look at the commit's .gitignore
     * @return array{0: string, 1: string}|null  what is wrong, and the command that fixes it with its comment
     */
    public static function problem(string $project, string $commit, ?string $remote = null, bool $gitignore = true): ?array
    {
        $git = new GitIgnore($project);
        $files = $git->unpushed($commit, $remote);
        if ($files !== []) {
            $names = implode(', ', array_map(fn ($file, $in) => "{$file} (in commit {$in})", array_keys($files), $files));
            $paths = implode(' ', array_map('escapeshellarg', array_keys($files)));
            $before = $git->before($commit, $remote);

            return ["a copy of .env, with its secrets, would go to your git remote: {$names}", match (true) {
                $git->onlyIn($commit, $remote) => "git rm --cached --ignore-unmatch {$paths} && git commit --amend  (takes it out of your last commit; the file stays on this computer)",
                $before !== null => "git reset --soft {$before} && git rm --cached --ignore-unmatch {$paths}  (undoes the commits you haven't pushed and keeps all your changes; then commit them again)",
                default => "git rebase -i --root  (mark that commit 'edit', then: git rm --cached {$paths}, git commit --amend, git rebase --continue)",
            }];
        }
        $missing = $gitignore ? $git->missing($commit) : [];

        return $missing === [] ? null : ['the .gitignore you committed lets copies of .env, with its secrets, into git: '.implode(', ', $missing),
            'composer server hooks gitignore  (adds those lines; then commit .gitignore and push again)'];
    }

    /** Those of these paths that are .env or a copy of it. @param  list<string>  $paths @return list<string> */
    public static function copies(array $paths): array
    {
        return array_values(array_filter($paths, fn ($path) => array_filter(GitIgnore::patterns(), fn ($p) => fnmatch($p, basename($path))) !== []));
    }
}
