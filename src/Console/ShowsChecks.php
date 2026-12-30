<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\HintLine;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;

/** A server's checks by group, each problem with its way out, and one line that sums them up: the same after setup as in health. */
trait ShowsChecks
{
    use ShowsExcuses;

    /**
     * @param  array<string, Result>  $results
     * @param  list<Status>|null  $only  the only results to show, or null for all
     * @return string|null the last group shown
     */
    private function checks(ServerReport $report, array $results, ?array $only = null, bool $details = false): ?string
    {
        $shown = null;
        $indent = str_repeat(' ', 30);
        foreach ($results as $check => $result) {
            if ($only !== null && ! in_array($result->status, $only, true)) {
                continue;
            }
            $group = $report->groups[$check] ?? (in_array($check, HealthRunner::OWN_ROWS, true) ? 'system' : '');
            if ($group !== $shown) {
                $this->group($group);
            }
            $this->row($result->status, $check, $this->said($result));
            $shown = $group;
            if ($details || $result->status === Status::Fail) {
                foreach (array_slice($result->details, 0, 15) as $detail) {
                    $this->line("{$indent}<fg=gray>{$detail}</>");
                }
            }
            $this->excuseLine($report->server, $check, $result, $details);
            // An excused one needs no repair (how to do it is in --details), and a skipped one is no problem.
            $fix = $result->hint !== null && ! in_array($result->status, [Status::Ok, Status::Skip], true)
                && ($result->was === null || $result->status !== Status::Excused || $details);
            foreach ($fix ? array_filter(array_map('trim', explode("\n", (string) $result->hint))) : [] as $hint) {
                [$label, $text, $comment] = HintLine::parse($hint);
                $this->arrow('cyan', $label, HintLine::show($text, $comment));
            }
            if (($fix || in_array($result->status, [Status::Fail, Status::Warn], true)) && ($or = self::orExcuse($report->server, $check, $result)) !== null) {
                $this->arrow('cyan', 'Excuse', $or);
            }
        }

        return $shown;
    }

    /**
     * The end of the report: how many problems, how long it took and the date, that what to do is above, and how to see only those.
     *
     * @param  array<string, ServerReport>  $reports
     * @param  list<Status>|null  $only  the only results that were shown, or null for all
     * @param  list<string>  $groups  the only groups that were checked
     * @param  bool  $tip  false for a command without --status
     * @param  float|null  $seconds  how long the checks took, or null to leave out the time and the date
     */
    private function summary(array $reports, ?array $only = null, array $groups = [], bool $tip = true, ?float $seconds = null): string
    {
        [$failed, $warned] = self::totals($reports);
        $when = $seconds === null ? '' : sprintf('<fg=gray>%.1fs. %s</>', $seconds, LocalTime::now()->format('M j, Y'));
        $seen = array_filter($reports, fn (ServerReport $r) => $r->reachable);
        $count = fn (Status $status) => array_sum(array_map(fn (ServerReport $r) => $r->count($status), $seen));
        $passed = self::passed($count(Status::Ok), count($reports) === 1 ? null : count($seen), $groups);
        $excused = $count(Status::Excused) === 0 ? '' : '<fg='.Status::Excused->color().">{$count(Status::Excused)} excused.</>";
        if ($failed === '' && $warned === '') {
            return implode(' ', array_filter(['<fg=green>✓</>', $passed, $excused, '<fg=green>No failures. No warnings.</>', $when]));
        }
        $worst = $failed === '' ? Status::Warn : Status::Fail;
        $start = ["<fg={$worst->color()}>{$worst->symbol()}</>", $passed, $excused];
        if ($warned === '' && array_filter($reports, fn (ServerReport $r) => $r->reachable && $r->worst() === Status::Fail) === []) {
            return implode(' ', array_filter([...$start, "<fg=red>{$failed}</>", $when]));   // only servers that don't answer: what to try is right there
        }
        $one = in_array($failed.$warned, ['1 failure.', '1 warning.'], true);
        $tip = ! $tip ? '' : '  <fg=gray>(--status=warn,fail shows only '.($one ? 'this' : 'these').')</>';
        $advice = '  <fg=cyan>→ Follow the advice above</>';
        if ($only !== null) {
            // A problem that is left out has no advice above: say it is there.
            $problems = [Status::Warn, Status::Fail];
            $hidden = array_sum(array_map(fn (Status $status) => in_array($status, $only, true) ? 0 : $count($status), $problems));
            $tip = $hidden === 0 ? '' : '  <fg=gray>('.($hidden === 1 ? '1 is hidden: --status=warn,fail shows it' : "{$hidden} are hidden: --status=warn,fail shows them").')</>';
            $hidden === $count(Status::Warn) + $count(Status::Fail) && $advice = '';
        }
        $said = array_filter([...$start, $failed === '' ? '' : "<fg=red>{$failed}</>", $warned === '' ? '' : "<fg=yellow>{$warned}</>", $when]);

        return implode(' ', $said).$advice.$tip;
    }

    /**
     * "37 checks passed.", "6 system checks passed.", "74 checks passed on 2 servers."; '' when none did.
     *
     * @param  list<string>  $groups
     */
    private static function passed(int $count, ?int $servers, array $groups): string
    {
        return $count === 0 ? '' : "<fg=green>{$count} ".(count($groups) === 1 ? "{$groups[0]} " : '').($count === 1 ? 'check' : 'checks').' passed'
            .($servers === null ? '' : " on {$servers} ".($servers === 1 ? 'server' : 'servers')).'.</>';
    }

    /**
     * The other way out, under every Fix: "→ Excuse  composer server excuse …", also to change an excuse or renew one
     * that ended. Null for a problem health has itself (it can't be excused), and for a check of the project's own
     * whose advice names the command already.
     */
    private static function orExcuse(Server $server, string $check, Result $result): ?string
    {
        if (in_array($check, HealthRunner::OWN_ROWS, true) || str_contains((string) $result->hint, 'composer server excuse')) {
            return null;
        }
        $for = ($result->excuse->all ?? false) ? 'all' : $server->name;

        return HintLine::show("composer server excuse --server={$for} --check={$check}", '');
    }

    /**
     * What failed and what warned, each '' when nothing did. One server: "1 failure. 2 warnings." (everyone
     * knows which one); more: "2 servers with failures. 3 warnings on 1 server."
     *
     * @param  array<string, ServerReport>  $reports
     * @return array{0: string, 1: string}
     */
    private static function totals(array $reports): array
    {
        $n = fn (int $count, string $word) => $count.' '.$word.($count === 1 ? '' : 's');
        $failing = array_filter($reports, fn (ServerReport $r) => $r->worst() === Status::Fail);
        $warnings = array_sum(array_map(fn (ServerReport $r) => $r->count(Status::Warn), $reports));
        if (count($reports) === 1) {
            // An unreachable server failed without any check that did.
            $failures = $failing === [] ? 0 : max(1, reset($failing)->count(Status::Fail));

            return [
                $failures === 0 ? '' : $n($failures, 'failure').'.',
                $warnings === 0 ? '' : $n($warnings, 'warning').'.',
            ];
        }
        $warned = count(array_filter($reports, fn (ServerReport $r) => $r->count(Status::Warn) > 0));

        return [
            $failing === [] ? '' : $n(count($failing), 'server').' with failures.',
            $warnings === 0 ? '' : $n($warnings, 'warning').' on '.$n($warned, 'server').'.',
        ];
    }

    /** A group's name, on a line of its own above its checks. */
    private function group(string $name): void
    {
        $this->line("  <fg=gray>{$name}</>");
    }

    private function row(Status $status, string $check, string $message): void
    {
        $this->line(sprintf('            <fg=%s>%s</> %-15s %s', $status->color(), $status->symbol(), $check, $message));
    }
}
