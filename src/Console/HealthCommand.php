<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\ConfigFile;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Excuse;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\HintLine;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use Symfony\Component\Console\Output\OutputInterface;

class HealthCommand extends Command
{
    use FirstServer;
    use ShowsExcuses;
    use Targets;

    /** When it ran, to read: Dec 26, 2026. Dates to type stay 2026-12-26. */
    private const DATE = 'M j, Y';

    protected $signature = 'server:health
        {servers?* : Shortcut for --server (names or tags)}
        {--server=* : Server names or tags, repeatable or comma-separated (default: all)}
        {--tag=* : Only servers with this tag}
        {--group=* : Only the checks health shows under this name: system, updates, access, software, app or website, comma-separated}
        {--category=* : (now --group)}
        {--check=* : Only these checks, by name}
        {--security : Only the security and patch checks: firewall, SSH, users and keys, fail2ban, updates, private files}
        {--list : One line per server: how many checks passed, warned and failed (with --warn: only servers with problems)}
        {--warn : Only warnings, failures and excused checks (every server still gets its summary line)}
        {--show=* : Only checks with these results: ok, warn, fail (or error), skip, excused, or not-ok for all but ok, comma-separated (with --list: only servers that have one)}
        {--details : Detail lines for every check, not only for failures}
        {--json : Print the results as JSON}';

    protected $description = 'Check the health of servers: updates, security, services, app, backups';

    /** Categories forced by --security (or a subclass). */
    protected array $categories = [];

    protected string $title = 'Health';

    /** What --category called the checks (to 0.1.1), and the group most of them are in. */
    private const OLD_CATEGORIES = ['patches' => 'updates', 'security' => 'access', 'web' => 'website', 'laravel' => 'app', 'python' => 'app', 'backup' => 'app', 'jobs' => 'app'];

    public function handle(ServerRepository $repository, HealthRunner $runner): int
    {
        Warning::show($this);
        if (($problem = $this->wrongShow()) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }
        $path = $this->laravel->configPath('server-kit.php');
        if (! $this->option('json') && ($notice = ConfigFile::notice(is_file($path) ? (array) require $path : null)) !== null) {
            $this->line("<fg=yellow>{$notice}</>");
        }
        foreach (['contact' => "messages to a site's contact need no test", 'restore' => "a server's backups need no restore test"] as $test => $unneeded) {
            $days = config("server-kit.{$test}_test_days");
            if ($this->option('json') || $days === null || (int) $days >= 1) {
                continue;
            }
            $this->line('<fg=yellow>SERVER_KIT_'.strtoupper($test)."_TEST_DAYS in .env must be 1 or more, so 30 is used. When {$unneeded}, say why: composer server excuse --check={$test}-test</>");
        }

        $servers = $repository->select($this->targets('servers'), $this->listOption('tag'));
        if ($servers === []) {
            $this->components->warn('No servers matched. Add SERVER_KIT_1_ALIAS, SERVER_KIT_1_HOST and SERVER_KIT_1_USER to .env.');

            return self::FAILURE;
        }

        if ($this->option('security')) {
            [$this->categories, $this->title] = [['security', 'patches'], 'Security'];
        }

        $groups = $this->listOption('group');
        if (($old = $this->listOption('category')) !== []) {
            $now = array_intersect(array_unique(array_map(fn (string $c) => self::OLD_CATEGORIES[$c] ?? $c, $old)), Check::GROUPS);
            $problem = '--category is now --group'.($now === [] ? ', with the names health shows: '.implode(', ', Check::GROUPS) : ': --group='.implode(',', $now)).'.';
        } else {
            $problem = self::nothingToCheck($runner, $servers, $this->categories, $this->listOption('check'), $groups);
        }
        if ($problem !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }

        $started = microtime(true);
        $reports = $runner->run($servers, $this->categories, $this->listOption('check'), $groups);
        $seconds = microtime(true) - $started;

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode(array_values(array_map(fn ($r) => $this->asArray($r), $reports)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);   // <...> in a message is text, not a colour
        } else {
            if ($this->title === 'Health' && $this->listOption('check') !== []) {
                $this->title = 'Some checks';
            }
            $this->render($reports, $seconds);
        }

        foreach ($reports as $report) {
            if ($report->worst() === Status::Fail) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /** What is wrong with --show, or null: a word it doesn't know must not look like "nothing found". */
    private function wrongShow(): ?string
    {
        if ((array) $this->option('show') === []) {
            return null;
        }
        $words = $this->listOption('show');
        $known = 'It takes: ok, warn, fail (or error), skip, excused, not-ok. For example: --show=warn,fail';
        $wrong = array_values(array_filter($words, fn (string $word) => self::statuses($word) === []));

        return match (true) {
            $words === [] => "--show needs a result to show. {$known}",
            $wrong !== [] => "--show doesn't know \"{$wrong[0]}\". {$known}",
            (bool) $this->option('warn') => '--warn and --show both say what to show. Leave one of the two out (--warn is the same as --show=warn,fail,excused).',
            default => null,
        };
    }

    /**
     * The results one word of --show stands for; none for a word it doesn't know.
     *
     * @return list<Status>
     */
    private static function statuses(string $word): array
    {
        return match ($word) {
            'not-ok' => [Status::Warn, Status::Fail, Status::Excused, Status::Skip],
            'error' => [Status::Fail],
            default => ($status = Status::tryFrom($word)) === null ? [] : [$status],
        };
    }

    /**
     * The only results to show (--warn, --show), or null for all of them.
     *
     * @return list<Status>|null
     */
    private function only(): ?array
    {
        if ($this->option('warn')) {
            return [Status::Warn, Status::Fail, Status::Excused];
        }
        $words = $this->listOption('show');

        return $words === [] ? null : array_merge(...array_map(self::statuses(...), $words));
    }

    /** A report for --json: with --show only those checks. Its status is still that of all of them. */
    private function asArray(ServerReport $report): array
    {
        $array = $report->toArray();
        $only = $this->option('warn') ? null : $this->only();   // --warn never changed the JSON
        if ($only !== null) {
            $words = array_map(fn (Status $status) => $status->value, $only);
            $array['checks'] = array_values(array_filter($array['checks'], fn (array $check) => in_array($check['status'], $words, true)));
        }

        return $array;
    }

    /**
     * Why what was asked for can't be checked, or null. Said, because a check that never ran would look like one that passed.
     *
     * @param  array<string, Server>  $servers
     * @param  list<string>  $categories
     * @param  list<string>  $only
     * @param  list<string>  $groups
     */
    private static function nothingToCheck(HealthRunner $runner, array $servers, array $categories, array $only, array $groups): ?string
    {
        $here = array_merge(...array_values(array_map(fn (Server $server) => $runner->checksFor($server), $servers)));
        $names = array_values(array_unique(array_map(fn (Check $check) => $check->name(), $here)));
        $on = count($servers) === 1 ? (string) array_key_first($servers) : 'these servers';
        sort($names);
        $all = EnvFile::checkNames();
        foreach ($only as $name) {
            if (! in_array($name, $names, true)) {
                return (in_array($name, $all, true) ? "The check {$name} doesn't run on {$on}." : "There is no check called {$name}.").' The checks: '.implode(', ', $names).'.';
            }
        }
        $known = array_values(array_intersect(Check::GROUPS, array_map(fn (Check $check) => $check->group(), $here)));
        if (($wrong = array_values(array_diff($groups, $known))) !== []) {
            return (in_array($wrong[0], Check::GROUPS, true) ? "No checks of the group {$wrong[0]} run on {$on}." : "There is no group called {$wrong[0]}.").' The groups: '.implode(', ', $known).'.';
        }
        foreach ($servers as $server) {
            if ($runner->checksFor($server, $categories, $only, $groups) !== []) {
                return null;
            }
        }

        return 'None of the checks you name is in the part you ask for'.($only === [] ? '' : ': '.implode(', ', $only)).'. Leave one of the two out.';
    }

    /**
     * The end of the report: how many problems, that what to do is above, and how to see only those.
     *
     * @param  array<string, ServerReport>  $reports
     */
    private function lastLine(array $reports): string
    {
        [$failed, $warned] = self::totals($reports);
        $seen = array_filter($reports, fn (ServerReport $r) => $r->reachable);
        $count = fn (Status $status) => array_sum(array_map(fn (ServerReport $r) => $r->count($status), $seen));
        $passed = $this->passed($count(Status::Ok), count($reports) === 1 ? null : count($seen));
        $excused = $count(Status::Excused) === 0 ? '' : '<fg='.Status::Excused->color().">{$count(Status::Excused)} excused.</>";
        if ($failed === '' && $warned === '') {
            return implode(' ', array_filter(['<fg=green>✓</>', $passed, $excused, '<fg=green>No failures. No warnings.</>']));
        }
        $worst = $failed === '' ? Status::Warn : Status::Fail;
        $start = $seen === [] ? [] : ["<fg={$worst->color()}>{$worst->symbol()}</>", $passed, $excused];   // nothing was checked on a server that doesn't answer
        if ($warned === '' && array_filter($reports, fn (ServerReport $r) => $r->reachable && $r->worst() === Status::Fail) === []) {
            return implode(' ', array_filter([...$start, "<fg=red>{$failed}</>"]));   // only servers that don't answer: what to try is right there
        }
        $one = in_array($failed.$warned, ['1 failure.', '1 warning.'], true);
        $tip = '  <fg=gray>(--warn shows only '.($one ? 'this' : 'these').')</>';
        $advice = '  <fg=cyan>→ Follow the advice above</>';
        if (($only = $this->only()) !== null) {
            // A problem --show leaves out has no advice above: say it is there.
            $problems = [Status::Warn, Status::Fail];
            $hidden = array_sum(array_map(fn (Status $status) => in_array($status, $only, true) ? 0 : $count($status), $problems));
            $tip = $hidden === 0 ? '' : '  <fg=gray>('.($hidden === 1 ? '1 is hidden: --warn shows it' : "{$hidden} are hidden: --warn shows them").')</>';
            $hidden === $count(Status::Warn) + $count(Status::Fail) && $advice = '';
        }
        $said = array_filter([...$start, $failed === '' ? '' : "<fg=red>{$failed}</>", $warned === '' ? '' : "<fg=yellow>{$warned}</>"]);

        return implode(' ', $said).$advice.$tip;
    }

    /** "37 checks passed.", "6 system checks passed.", "74 checks passed on 2 servers."; '' when none did. */
    private function passed(int $count, ?int $servers): string
    {
        $groups = $this->listOption('group');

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

    protected function atTerminal(): bool
    {
        return defined('STDIN') && stream_isatty(STDIN);
    }

    /**
     * "website" example.com: the server's name, and its site as visitors type it, with the port when that is
     * not 80 or 443 (example.com:4443). Only the name for a server without a site.
     */
    private static function subject(Server $server): string
    {
        $host = Provision::siteHost($server);
        $port = Provision::sitePort($server);

        return "\"{$server->name}\"".($host === '' ? '' : " {$host}".(in_array($port, [80, 443], true) ? '' : ":{$port}"));
    }

    /** What the report comes to, before the server's name: Healthy Server, Unhealthy Server, ... */
    private function verdict(ServerReport $report): string
    {
        return match (true) {
            ! $report->reachable => 'Unreachable Server',
            $this->title !== 'Health' => "{$this->title} of Server",   // only some of the checks: no word on its health
            default => match ($report->worst()) {
                Status::Fail => 'Unhealthy Server',
                Status::Warn => 'Server with warnings',
                default => 'Healthy Server',
            },
        };
    }

    /** Why it can't be reached, then what may be the case, each with a question mark: which one it is, only you can tell. */
    private function unreachable(ServerReport $report): void
    {
        $this->group('access');
        $this->row(Status::Fail, 'connect', $report->ssh?->said() ?? (string) $report->error);
        $tries = $report->ssh->tries ?? [];
        $width = max([14, ...array_map(fn ($try) => mb_strlen($try[0]) + 2, $tries)]);   // 14: in line with the message above
        foreach ($tries as [$maybe, $answer]) {
            [$text, $comment] = preg_match('/^(composer server .*?)  \((.+)\)$/', $answer, $m) === 1 ? [$m[1], $m[2]] : [$answer, ''];
            $copy = preg_match('~^(composer |https:)~', $text) === 1;
            $this->line(str_repeat(' ', 14).'<fg=cyan>? '.mb_str_pad($maybe, $width).'</>'.($copy ? HintLine::show($text, $comment) : $text));
        }
    }

    /**
     * The report's results with the lines that say which server it is among those of system, by name like the rest.
     *
     * @return array<string, Result>
     */
    private function withWhich(ServerReport $report): array
    {
        if (($groups = $this->listOption('group')) !== [] && ! in_array('system', $groups, true)) {
            return $report->results;
        }
        $in = fn (string $group) => array_filter($report->results, fn ($check) => ($report->groups[$check] ?? '') === $group, ARRAY_FILTER_USE_KEY);
        $system = ['alias' => Result::ok($report->server->name), 'type' => Result::ok($report->server->type)] + $in('system');
        ksort($system, SORT_STRING);

        return $in('check') + $system + $report->results;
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

    /** @param  array<string, ServerReport>  $reports */
    private function render(array $reports, float $seconds): void
    {
        $this->newLine();
        // Said at the top: a part of the checks must not pass for a healthy server.
        $groups = array_intersect(Check::GROUPS, $this->listOption('group'));
        $part = $groups === [] ? null : implode(', ', $groups).' only';
        if ($this->option('list')) {
            // A table has no place for the time by each server.
            $servers = count($reports) === 1 ? '1 server' : count($reports).' servers';
            $this->line(sprintf('<options=bold>%s</>%s of %s, at %s, in %.1fs', $this->title, $part === null ? '' : " ({$part})", $servers, LocalTime::now()->format(self::DATE), $seconds));
            $this->renderList($reports, max(array_map(fn ($r) => mb_strlen($r->server->name), $reports)) + 2);

            return;
        }

        $only = $this->only();
        foreach (array_values($reports) as $i => $report) {
            $i === 0 || $this->newLine();
            $worst = $report->worst();
            $head = "<fg={$worst->color()}>{$worst->symbol()}</> <options=bold>{$this->verdict($report)} ".self::subject($report->server).'</>';

            if (! $report->reachable) {
                $this->line("{$head} <fg=gray>· {$report->server->destination()}</>");
                $this->unreachable($report);

                continue;
            }

            $counts = array_filter([
                $part,
                $report->count(Status::Ok) ? "<fg=green>{$report->count(Status::Ok)} ok</>" : null,
                $report->count(Status::Warn) ? "<fg=yellow>{$report->count(Status::Warn)} warning".($report->count(Status::Warn) > 1 ? 's' : '').'</>' : null,
                $report->count(Status::Fail) ? "<fg=red>{$report->count(Status::Fail)} failed</>" : null,
                $report->count(Status::Excused) ? '<fg='.Status::Excused->color().">{$report->count(Status::Excused)} excused</>" : null,
                $report->count(Status::Skip) ? "<fg=gray>{$report->count(Status::Skip)} skipped</>" : null,
            ]);
            $this->line(implode(' · ', [$head, ...$counts]));
            if ($only === null) {
                $took = count($reports) === 1 ? $seconds : $report->seconds;
                $this->group('check');
                $this->row(Status::Ok, 'at', LocalTime::now()->format(self::DATE));
                $this->row(Status::Ok, 'duration', sprintf('%.1fs', $took));
            }

            $shown = $only === null ? 'check' : null;   // the group whose name is out
            $indent = str_repeat(' ', 30);
            foreach ($only === null ? $this->withWhich($report) : $report->results as $check => $result) {
                if ($only !== null && ! in_array($result->status, $only, true)) {
                    continue;
                }
                $group = $report->groups[$check] ?? (in_array($check, HealthRunner::OWN_ROWS, true) ? 'system' : '');
                if ($group !== $shown) {
                    $this->group($group);
                }
                $this->row($result->status, $check, $this->said($result));
                $shown = $group;
                if ($this->option('details') || $result->status === Status::Fail) {
                    foreach (array_slice($result->details, 0, 15) as $detail) {
                        $this->line("{$indent}<fg=gray>{$detail}</>");
                    }
                }
                $this->excuseLine($report->server, $check, $result, (bool) $this->option('details'));
                // An excused one needs no repair (how to do it is in --details), and a skipped one is no problem.
                $fix = $result->hint !== null && ! in_array($result->status, [Status::Ok, Status::Skip], true)
                    && ($result->was === null || $result->status !== Status::Excused || $this->option('details'));
                foreach ($fix ? array_filter(array_map('trim', explode("\n", (string) $result->hint))) : [] as $hint) {
                    [$label, $text, $comment] = HintLine::parse($hint);
                    $this->arrow('cyan', $label, HintLine::show($text, $comment));
                }
                if (($fix || in_array($result->status, [Status::Fail, Status::Warn], true)) && ($or = self::orExcuse($report->server, $check, $result)) !== null) {
                    $this->arrow('cyan', 'Excuse', $or);
                }
            }
            if ($only !== null && $shown === null && ! $this->option('warn')) {
                $this->line('  <fg=gray>No check has this result: '.implode(', ', $this->listOption('show')).'</>');
            }
        }

        $this->newLine();
        $this->line($this->lastLine($reports));
    }

    /**
     * One line per server, in the order they're configured: its domain and address,
     * then how many checks passed, warned and failed. Unhealthy servers stand out at a
     * glance; health --server=NAME (without --list) shows the details.
     *
     * @param  array<string, ServerReport>  $reports
     */
    private function renderList(array $reports, int $width): void
    {
        $only = $this->option('warn') ? [Status::Warn, Status::Fail] : $this->only();   // --warn: an excuse alone is no reason to list a server
        // A server that can't be reached stays: none of its checks could run.
        $shown = array_filter($reports, fn (ServerReport $r) => $only === null || ! $r->reachable || array_filter($only, fn (Status $status) => $r->count($status) > 0) !== []);
        $domain = fn (ServerReport $r) => $r->server->url === null ? 'no domain' : (string) parse_url($r->server->url, PHP_URL_HOST);
        // Each column is as wide as its longest value or its heading.
        $width = max($width, mb_strlen('Server') + 2);
        $domainWidth = max(mb_strlen('Domain'), ...array_values(array_map(fn ($r) => mb_strlen($domain($r)), $reports))) + 2;
        $hostWidth = max(mb_strlen('Address'), ...array_values(array_map(fn ($r) => mb_strlen($r->server->address()), $reports))) + 2;

        // Tags, only when some server has any.
        $tags = fn (ServerReport $r) => implode(', ', $r->server->tags);
        $tagsWidth = array_filter($reports, fn ($r) => $r->server->tags !== []) === [] ? 0
            : max(mb_strlen('Tags'), ...array_values(array_map(fn ($r) => mb_strlen($tags($r)), $reports))) + 2;

        // Open ports, only when some server's firewall was read. Their colour tags don't count towards the width.
        $open = fn (ServerReport $r) => ($r->results['firewall'] ?? null)->open ?? '';
        $shownWidth = fn (ServerReport $r) => mb_strlen(strip_tags($open($r)));
        $openWidth = array_filter($reports, fn ($r) => $open($r) !== '') === [] ? 0
            : max(mb_strlen('Open ports'), ...array_values(array_map($shownWidth, $reports))) + 2;

        $columns = ['Pass' => Status::Ok, 'Warn' => Status::Warn, 'Fail' => Status::Fail];
        if (array_filter($reports, fn (ServerReport $r) => $r->count(Status::Excused) > 0) !== []) {
            $columns['Excused'] = Status::Excused;
        }
        if (in_array(Status::Skip, $only ?? [], true)) {
            $columns['Skipped'] = Status::Skip;   // only when asked for: a skipped check is no news
        }

        $this->newLine();
        if ($shown !== []) {
            $this->line('<fg=gray>'.mb_str_pad('Server', $width).mb_str_pad('Domain', $domainWidth).mb_str_pad('Address', $hostWidth).($tagsWidth === 0 ? '' : mb_str_pad('Tags', $tagsWidth))
                .($openWidth === 0 ? '' : mb_str_pad('Open ports', $openWidth)).implode('  ', array_keys($columns)).'</>');
        }
        foreach ($shown as $report) {
            $name = str_pad($report->server->name, $width);
            $where = sprintf(
                '<fg=%s>%s</><fg=gray>%s</>',
                $report->server->url === null ? 'gray' : 'default', mb_str_pad($domain($report), $domainWidth), mb_str_pad($report->server->address(), $hostWidth),
            ).($tagsWidth === 0 ? '' : '<fg=gray>'.mb_str_pad($tags($report), $tagsWidth).'</>');
            if (! $report->reachable) {
                $this->line("<options=bold>{$name}</>{$where}<fg=red>✗ ".($report->ssh->message ?? strtok((string) $report->error, "\n")).'</>');

                continue;
            }
            // One column each, as wide as its heading; a zero is left blank.
            $counts = '';
            foreach ($columns as $heading => $status) {
                $n = $report->count($status);
                $counts .= ($n ? "<fg={$status->color()}>{$n}</>" : '').str_repeat(' ', strlen($heading) + 2 - ($n ? strlen((string) $n) : 0));
            }
            $ports = $openWidth === 0 ? '' : $open($report).str_repeat(' ', $openWidth - $shownWidth($report));
            $this->line(rtrim("<options=bold>{$name}</>{$where}{$ports}{$counts}"));
        }

        $failing = array_keys(array_filter($reports, fn ($r) => $r->worst() === Status::Fail));
        $warning = array_keys(array_filter($reports, fn ($r) => $r->worst() === Status::Warn));
        $ok = count($reports) - count($failing) - count($warning);
        $this->newLine();
        if ($shown === []) {
            $this->line($this->option('warn') ? '<fg=green>No server has a warning or failure.</>'
                : '<fg=gray>No server has a check with this result: '.implode(', ', $this->listOption('show')).'.</>');
        }
        $this->line(implode(' · ', array_filter([
            "<fg=green>{$ok} healthy</>",
            $warning ? '<fg=yellow>'.count($warning).' with warnings</>' : null,
            $failing ? '<fg=red>'.count($failing).' failing</>' : null,
        ])));
        $problems = array_merge($failing, $warning);
        if ($problems !== []) {
            $names = implode(',', array_slice($problems, 0, 5)).(count($problems) > 5 ? ',…' : '');
            $this->line("<fg=gray>The details, and what to do about each problem:</> composer server health --server={$names}");
        }
    }
}
