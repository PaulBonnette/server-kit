<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Project;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * deploy --commit-and-push: the server gets what is on origin, so show what isn't there
 * yet, let it be read, and once agreed commit all of it and push.
 */
trait CommitsChanges
{
    /** False when deploy should stop: not agreed to, or git refused. */
    private function commitChanges(string $branch, bool $agreed = false): bool
    {
        $git = function (array $args, ?string $cwd = null): Process {
            $process = new Process(['git', ...$args], $cwd ?? Project::path());
            $process->setTimeout(600);   // a pre-push hook runs the project's tests
            $process->run();

            return $process;
        };

        // On another branch nothing is committed: deploy says so and how to switch.
        if (trim($git(['branch', '--show-current'])->getOutput()) !== $branch) {
            return true;
        }
        $root = trim($git(['rev-parse', '--show-toplevel'])->getOutput());
        $status = $git(['status', '--porcelain', '-z', '-uall', '--no-renames'], $root);
        if (! $status->isSuccessful()) {
            $this->components->error("Couldn't read the changes: ".trim($status->getErrorOutput()));

            return false;
        }
        $changes = [];
        foreach (array_filter(explode("\0", $status->getOutput())) as $entry) {
            $changes[substr($entry, 3)] = substr($entry, 0, 2);
        }

        $ahead = $git(['rev-list', '--count', "origin/{$branch}..HEAD"]);
        $unpushed = $ahead->isSuccessful() ? (int) $ahead->getOutput() : 0;
        if ($changes === [] && $unpushed === 0) {
            $this->line('<fg=green>✓</> nothing to commit or push');

            return true;
        }

        $raw = fn (string $text) => $this->output->writeln($text, OutputInterface::OUTPUT_RAW);
        $this->newLine();
        if ($unpushed > 0) {
            $this->line("<options=bold>Committed, not pushed yet</> ({$unpushed})");
            $raw(rtrim($git(['log', '--format=  %h %s', "origin/{$branch}..HEAD"])->getOutput()));
        }
        if ($changes !== []) {
            $this->line('<options=bold>Not committed yet</> ('.count($changes).')');
            foreach ($changes as $path => $state) {
                $raw('  '.str_pad(match (true) {
                    $state === '??' || str_contains($state, 'A') => 'new',
                    str_contains($state, 'D') => 'deleted',
                    default => 'changed',
                }, 9).$path);
            }
            // git add takes everything .gitignore doesn't: point at what looks like it holds a secret.
            $secret = preg_grep('~(^|/)(\.env(\.(?!example$)[^/]*)?|id_(rsa|ed25519|ecdsa)|auth\.json)$|\.(pem|key|p12)$~', array_keys($changes));
            if ($secret !== []) {
                $this->line('<fg=yellow>!</> These may hold passwords or keys: '.implode(', ', $secret));
                $this->line('  <fg=gray>To keep one out: answer no, add it to .gitignore, and run this again.</>');
            }
        }

        if (! $agreed && $this->confirm('See the changes line by line?', true)) {
            if ($unpushed > 0) {
                $raw(rtrim($git(['diff', "origin/{$branch}...HEAD"], $root)->getOutput()));
            }
            foreach ($changes as $path => $state) {
                // A new file has nothing to compare with: show all of it.
                $raw(rtrim($git($state === '??'
                    ? ['diff', '--no-index', '--', '/dev/null', $path]
                    : ['diff', 'HEAD', '--', $path], $root)->getOutput()));
            }
        }

        $what = $changes === [] ? 'Push these commits' : 'Commit all of it and push';
        if (! $agreed && ! $this->confirm("{$what} to origin/{$branch}?", false)) {
            $this->line('Nothing was committed, pushed or deployed.');

            return false;
        }

        if ($changes !== []) {
            $count = count($changes) === 1 ? '1 file' : count($changes).' files';
            $message = (string) $this->ask('Commit message', "Update {$count}");
            foreach ([['add', '-A'], ['commit', '-q', '-m', $message]] as $args) {
                $step = $git($args, $root);
                if (! $step->isSuccessful()) {
                    $this->components->error("git {$args[0]} failed:");
                    $raw(trim($step->getErrorOutput().$step->getOutput()));

                    return false;
                }
            }
            $this->line('<fg=green>✓</> committed');
        }

        $push = $git(['push', 'origin', $branch], $root);
        if (! $push->isSuccessful()) {
            $this->components->error("The push didn't go through; your commit is kept on this computer. What git said:");
            $said = trim($push->getOutput().$push->getErrorOutput());
            $raw($said);
            // Stopped by our own pre-push check: origin has nothing to do with it.
            if (str_contains($said, 'nothing was pushed')) {
                $this->line('  The check above stopped the push. Fix what it says, then: composer server deploy --commit-and-push');
            } else {
                $this->line('  If origin has commits you lack: git pull --rebase');
                $this->line('  Then: composer server deploy --commit-and-push');
            }

            return false;
        }
        $this->line("<fg=green>✓</> pushed to origin/{$branch}");

        return true;
    }
}
