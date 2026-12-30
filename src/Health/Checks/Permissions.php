<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\FileSearch;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Can someone read or change what they shouldn't? Passwords and keys others can read, settings and logins others can
 * change, files for everyone, and files of nobody.
 */
class Permissions extends Check
{
    public function name(): string
    {
        return 'permissions';
    }

    public function category(): string
    {
        return 'security';
    }

    public function advice(Server $server): ?string
    {
        return FileSearch::advice($server);
    }

    public function slow(): bool
    {
        return true;
    }

    public function command(Server $server): ?string
    {
        return FileSearch::command();
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $lines = FileSearch::read($output);
        if ($lines instanceof Result) {
            return $lines;
        }

        $results = $this->permissions($server, $lines['file']);
        $run = "composer server run --server={$server->name} -- ";
        foreach ([
            'open' => ['everyone on the server may change', 'chmod o-w', ''],
            'nobody' => ['no user on the server owns', 'chown root:root', '  (or give it to the user it is for)'],
        ] as $kind => [$what, $command, $comment]) {
            $paths = $lines[$kind] ?? [];
            $count = (int) ($lines["count-{$kind}"][0] ?? 0);
            if ($count > 0 && $paths !== []) {
                $results[] = Result::warn($count === 1 ? "{$paths[0]}: {$what} it" : "{$paths[0]} and ".($count - 1)." more: {$what} them", $count === 1 ? [] : $paths)
                    ->withHint("Run: {$run}sudo {$command} ".implode(' ', array_map(FileSearch::path(...), array_slice($paths, 0, 5))).$comment);
            }
        }

        return Result::worst([...$results, ...FileSearch::unfinished($server, $lines)], 'private files are private, no files open to everyone');
    }

    /**
     * @param  list<string>  $files  "kind mode user group path"
     * @return list<Result>
     */
    private function permissions(Server $server, array $files): array
    {
        $results = [];
        foreach ($files as $line) {
            [$kind, $mode, $user, $group, $path] = explode(' ', $line, 5) + [1 => '0', '', '', ''];
            $mode = (int) octdec($mode);
            $owner = str_starts_with($kind, 'login:') ? substr($kind, 6) : 'root';
            // A group of the owner's own is the owner.
            $change = ($mode & 0002) !== 0 || (($mode & 0020) !== 0 && ! in_array($group, ['root', $owner], true)) || ! in_array($user, ['root', $owner], true);
            $read = match ($kind) {
                'secret' => ($mode & 0004) !== 0 || (($mode & 0040) !== 0 && ! in_array($group, ['root', 'shadow'], true)),
                'key' => ($mode & 0004) !== 0 || (($mode & 0040) !== 0 && ! in_array($group, ['root', 'ssh_keys'], true)),
                default => false,
            };
            if (! $change && ! $read) {
                continue;
            }
            $right = match ($kind) {
                'secret' => 'chown root:shadow '.FileSearch::path($path).' && sudo chmod 640',
                'key' => 'chown root:root '.FileSearch::path($path).' && sudo chmod 600',
                default => "chown {$owner} ".FileSearch::path($path).' && sudo chmod go-w',
            };
            $what = match ($kind) {
                'secret' => 'password hashes',
                'key' => "the server's SSH key",
                'settings' => 'who may log in and become root',
                default => "the keys that log in as {$owner}",
            };
            $results[] = Result::fail("{$path}: others can ".($change ? 'change' : 'read')." {$what}")
                ->withHint("Run: composer server run --server={$server->name} -- ".escapeshellarg("sudo {$right} ".FileSearch::path($path)));
        }

        return $results;
    }
}
