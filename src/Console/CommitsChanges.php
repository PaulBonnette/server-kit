<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Deploy\PushGuard;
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
            $this->line('  <fg=green>✓</> nothing to commit or push');

            return true;
        }

        // Secrets can't be taken back once they are pushed: stop before anything is committed.
        $copies = PushGuard::copies(array_keys(array_filter($changes, fn ($state) => ! str_contains($state, 'D'))));
        if ($copies !== []) {
            $this->components->error('Nothing was committed or pushed: a copy of .env, with its secrets, would go to your git remote: '.implode(', ', $copies));
            $this->line('  <fg=cyan>→ Fix</>  git rm --cached '.implode(' ', array_map('escapeshellarg', $copies)).'  (takes it out of git; the file stays on this computer)');

            return false;
        }
        if ($unpushed > 0 && ($problem = PushGuard::problem(Project::path(), 'HEAD', 'origin', false)) !== null) {
            $this->components->error("Nothing was committed or pushed: {$problem[0]}");
            $this->line("  <fg=cyan>→ Fix</>  {$problem[1]}");

            return false;
        }

        $raw = fn (string $text) => $this->output->writeln($text, OutputInterface::OUTPUT_RAW);
        $this->newLine();
        if ($unpushed > 0) {
            $this->line("<options=bold>▸ Committed, not pushed yet</> ({$unpushed})");
            $raw(rtrim($git(['log', '--format=  %h %s', "origin/{$branch}..HEAD"])->getOutput()));
        }
        if ($changes !== []) {
            $this->line('<options=bold>▸ Not committed yet</> ('.count($changes).')');
            foreach ($changes as $path => $state) {
                $raw('  '.str_pad(match (true) {
                    $state === '??' || str_contains($state, 'A') => 'new',
                    str_contains($state, 'D') => 'deleted',
                    default => 'changed',
                }, 9).$path);
            }
            // git add takes everything .gitignore doesn't: point at what looks like it holds a secret.
            $secret = preg_grep('~(^|/)(\.env(\.(?!example$)[^/]*|\~)?|#\.env#|\.\.env\.[^/]*|id_(rsa|ed25519|ecdsa)|auth\.json)$|\.(pem|key|p12)$~', array_keys($changes));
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
            $this->line('<fg=yellow>!</> Nothing was committed, pushed or deployed.');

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
            $this->line('  <fg=green>✓</> committed');
        }

        // The push runs the pre-push check first (PHPStan, Pint, the tests): that can take minutes, so say so, show its
        // output as it comes (on a terminal it is the same live line the check shows, with the time so far), and
        // remember how long the push took for next time.
        $timings = new \PaulBonnette\ServerKit\Deploy\CheckTimings();
        $project = Project::path();
        $hookOn = (new \PaulBonnette\ServerKit\Deploy\PrePushHook($project))->state() === \PaulBonnette\ServerKit\Deploy\PrePushHook::INSTALLED;
        $usually = $timings->estimate($project, 'git push');
        $this->newLine();
        $this->line("<options=bold>▸ Pushing to origin/{$branch}</>");
        $this->line('  <fg=gray>…</> '.($hookOn ? 'the pre-push check runs first (PHPStan, Pint, the tests), its output follows' : 'sending your commits')
            .($usually !== null ? '. This usually takes '.\PaulBonnette\ServerKit\Deploy\CheckTimings::say($usually) : ''));
        $tty = Process::isTtySupported() && $this->output->isDecorated() && function_exists('stream_isatty') && @stream_isatty(STDOUT);
        $before = $git(['rev-parse', '--short', "origin/{$branch}"]);
        $range = $before->isSuccessful() ? trim($before->getOutput()) : '';
        $push = new Process(['git', 'push', '--quiet', 'origin', $branch], $root);   // git's own counting lines would sit at the left edge: we say the result ourselves
        $push->setTimeout(1800);
        $tty && $push->setTty(true);
        $this->testing !== null && $push->setEnv(['SERVER_KIT_TESTING' => (string) $this->testing]);   // what the pre-push check runs
        $began = microtime(true);
        try {
            $push->run($tty ? null : fn ($type, $data) => $this->output->write($data, false, OutputInterface::OUTPUT_RAW));
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
            $this->components->error("The push took longer than 30 minutes and was stopped; your commit is kept on this computer. Run the checks on their own to see which is slow: composer server check");

            return false;
        }
        $took = (int) round(microtime(true) - $began);
        if (! $push->isSuccessful()) {
            $said = trim($push->getOutput().$push->getErrorOutput());   // empty on a terminal: it was shown as it came
            $this->components->error("The push didn't go through; your commit is kept on this computer.".($said !== '' && ! $tty ? '' : ' What git said is above.'));
            // Stopped by our own pre-push check: origin has nothing to do with it.
            if (str_contains($said, 'nothing was pushed') || ($tty && $hookOn)) {
                $this->line('  If a check above failed, fix what it says, then: composer server deploy --commit-and-push');
                $tty && $this->line('  If git refused instead (origin has commits you lack): git pull --rebase, then the same command.');
            } else {
                $this->line('  If origin has commits you lack: git pull --rebase');
                $this->line('  Then: composer server deploy --commit-and-push');
            }

            return false;
        }
        $timings->record($project, 'git push', $took);
        $time = $took >= 60 ? intdiv($took, 60).'m '.str_pad((string) ($took % 60), 2, '0', STR_PAD_LEFT).'s' : "{$took}s";
        $after = $git(['rev-parse', '--short', 'HEAD']);
        $range .= $range !== '' && $after->isSuccessful() ? '..'.trim($after->getOutput()) : '';
        $this->line('  <fg=green>✓</> pushed '.($range !== '' ? "{$range} " : '')."to origin/{$branch} <fg=gray>({$time})</>");
        $this->pushedWithoutTests = $this->testing === 0;

        return true;
    }
}
