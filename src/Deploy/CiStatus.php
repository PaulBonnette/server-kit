<?php

namespace PaulBonnette\ServerKit\Deploy;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Did the project's CI (GitHub Actions, or any service that reports to GitHub) pass for one commit?
 * Asked with the GitHub CLI, which already holds the login. For projects too big, or needing too
 * much, to test on this computer.
 */
final class CiStatus
{
    /**
     * Null when the commit passed, else why it can't be deployed, in plain words.
     *
     * @param  list<array{name: string, state: string}>  $results  state: success, neutral, skipped, pending or anything else (failed)
     * @param  list<string>  $required  names that must be among them, on top of nothing having failed
     */
    public static function problem(array $results, array $required = []): ?string
    {
        if ($results === []) {
            return 'no CI results for this commit yet. Wait for CI to start, or check that the repository has a workflow that runs on this branch';
        }
        $names = fn (array $rows) => implode(', ', array_unique(array_column($rows, 'name')));
        $failed = array_filter($results, fn (array $r) => ! in_array($r['state'], ['success', 'neutral', 'skipped', 'pending'], true));
        if ($failed !== []) {
            return 'CI failed: '.$names($failed);
        }
        $pending = array_filter($results, fn (array $r) => $r['state'] === 'pending');
        if ($pending !== []) {
            return 'CI is still running: '.$names($pending).'. Deploy again when it has finished';
        }
        $passed = array_column(array_filter($results, fn (array $r) => $r['state'] === 'success'), 'name');
        if (($missing = array_diff($required, $passed)) !== []) {
            return 'CI did not run '.implode(', ', $missing).' (it ran: '.$names($results).')';
        }

        return $passed === [] ? 'every CI job was skipped, so nothing was tested' : null;
    }

    /**
     * What GitHub has for the commit: check runs (Actions) and commit statuses (other services).
     *
     * @return list<array{name: string, state: string}>
     */
    public static function results(GitRemote $repo, string $commit): array
    {
        $base = "repos/{$repo->path}/commits/{$commit}";
        $rows = [
            ...self::gh($repo->host, "{$base}/check-runs?per_page=100", '.check_runs[] | [.name, (if .status == "completed" then .conclusion else "pending" end)] | @tsv'),
            ...self::gh($repo->host, "{$base}/status?per_page=100", '.statuses[] | [.context, .state] | @tsv'),
        ];

        return array_map(function (string $row) {
            [$name, $state] = explode("\t", $row) + [1 => ''];

            return ['name' => $name, 'state' => $state];
        }, $rows);
    }

    /** @return list<string> */
    private static function gh(string $host, string $path, string $jq): array
    {
        $process = new Process(['gh', 'api', '--hostname', $host, '--paginate', $path, '--jq', $jq]);
        $process->setTimeout(60);
        $process->run();
        if ($process->getExitCode() === 127) {
            throw new RuntimeException('CI results are read with the GitHub CLI, which is not on this computer: sudo apt install gh, then gh auth login');
        }
        if (! $process->isSuccessful()) {
            throw new RuntimeException("GitHub did not answer for {$host}: ".trim($process->getErrorOutput()).'. Log in with: gh auth login');
        }

        return array_values(array_filter(preg_split('/\R/', trim($process->getOutput()))));
    }
}
