<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\ConfigFile;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\ServerRepository;

class HealthCommand extends Command
{
    use FirstServer;
    use Targets;

    protected $signature = 'server:health
        {servers?* : Shortcut for --server (names or tags)}
        {--server=* : Server names or tags, repeatable or comma-separated (default: all)}
        {--tag=* : Only servers with this tag}
        {--category=* : Only checks in this category (system, patches, security, software, web, laravel, backup, jobs)}
        {--check=* : Only these checks, by name}
        {--list : One line per server: its worst problem (with --warn: only servers with problems)}
        {--warn : Only warnings and failures (every server still gets its summary line)}
        {--details : Detail lines for every check, not only for failures}
        {--json : Print the results as JSON}';

    protected $description = 'Check the health of servers: updates, security, services, app, backups';

    /** Categories forced by a subclass (audit). */
    protected array $categories = [];

    protected string $title = 'Health';

    public function handle(ServerRepository $repository, HealthRunner $runner): int
    {
        Warning::show($this);
        $path = $this->laravel->configPath('server-kit.php');
        if (! $this->option('json') && ($notice = ConfigFile::notice(is_file($path) ? (array) require $path : null)) !== null) {
            $this->line("<fg=yellow>{$notice}</>");
        }

        $servers = $repository->select($this->targets('servers'), $this->listOption('tag'));
        if ($servers === []) {
            $this->components->warn('No servers matched. Add SERVER_KIT_1_ALIAS, SERVER_KIT_1_HOST and SERVER_KIT_1_USER to .env.');

            return self::FAILURE;
        }

        $started = microtime(true);
        $reports = $runner->run(
            $servers,
            $this->categories ?: $this->listOption('category'),
            $this->listOption('check'),
        );
        $seconds = microtime(true) - $started;

        if ($this->option('json')) {
            $this->line(json_encode(array_values(array_map(fn ($r) => $r->toArray(), $reports)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->render($reports, $seconds);
        }

        foreach ($reports as $report) {
            if ($report->worst() === Status::Fail) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /** @param  array<string, ServerReport>  $reports */
    private function render(array $reports, float $seconds): void
    {
        $this->newLine();
        $this->line(sprintf(
            '<options=bold>%s</> · %d server%s · %s · %.1fs',
            $this->title, count($reports), count($reports) === 1 ? '' : 's', now()->format('Y-m-d H:i'), $seconds,
        ));

        $width = max(array_map(fn ($r) => mb_strlen($r->server->name), $reports)) + 2;

        if ($this->option('list')) {
            $this->renderList($reports, $width);

            return;
        }

        foreach ($reports as $report) {
            $this->newLine();
            $name = str_pad($report->server->name, $width);
            $host = "<fg=gray>{$report->server->destination()} · {$report->server->type}</>";

            if (! $report->reachable) {
                $this->line("<fg=red>✗</> <options=bold>{$name}</>{$host}");
                $this->line("    <fg=red>{$report->error}</>");

                continue;
            }

            $worst = $report->worst();
            $counts = array_filter([
                $report->count(Status::Ok) ? "<fg=green>{$report->count(Status::Ok)} ok</>" : null,
                $report->count(Status::Warn) ? "<fg=yellow>{$report->count(Status::Warn)} warning".($report->count(Status::Warn) > 1 ? 's' : '').'</>' : null,
                $report->count(Status::Fail) ? "<fg=red>{$report->count(Status::Fail)} failed</>" : null,
                $report->count(Status::Skip) ? "<fg=gray>{$report->count(Status::Skip)} skipped</>" : null,
            ]);
            $this->line("<fg={$worst->color()}>{$worst->symbol()}</> <options=bold>{$name}</>{$host}  ".implode(' · ', $counts));

            foreach ($report->results as $check => $result) {
                if ($this->option('warn') && ! in_array($result->status, [Status::Fail, Status::Warn], true)) {
                    continue;
                }
                $this->line(sprintf(
                    '    <fg=%s>%s</> %-13s %s',
                    $result->status->color(), $result->status->symbol(), $check, $result->message,
                ));
                if ($this->option('details') || $result->status === Status::Fail) {
                    foreach (array_slice($result->details, 0, 15) as $detail) {
                        $this->line("                    <fg=gray>{$detail}</>");
                    }
                }
                if ($result->hint !== null && $result->status !== Status::Ok) {
                    $this->line("                    <fg=cyan>→ {$result->hint}</>");
                }
            }
        }

        $failed = count(array_filter($reports, fn ($r) => $r->worst() === Status::Fail));
        $this->newLine();
        $tip = $this->option('warn') ? '' : ' <fg=gray>(--warn shows only warnings and failures)</>';
        $failed === 0
            ? $this->line('<fg=green>No failures.</>'.$tip)
            : $this->line("<fg=red>{$failed} server".($failed === 1 ? '' : 's').' with failures.</>'.$tip);
    }

    /**
     * One line per server, worst first: its worst problem, and how many more.
     * For a quick look at many servers; health --server=NAME shows the rest.
     *
     * @param  array<string, ServerReport>  $reports
     */
    private function renderList(array $reports, int $width): void
    {
        $order = array_keys($reports);
        uasort($reports, fn (ServerReport $a, ServerReport $b) => [$b->worst()->weight(), array_search($a->server->name, $order, true)]
            <=> [$a->worst()->weight(), array_search($b->server->name, $order, true)]);

        $this->newLine();
        $shown = 0;
        foreach ($reports as $report) {
            $worst = $report->worst();
            if ($this->option('warn') && ! in_array($worst, [Status::Fail, Status::Warn], true)) {
                continue;
            }
            $shown++;
            $name = str_pad($report->server->name, $width);
            $mark = "<fg={$worst->color()}>{$worst->symbol()}</>";

            if (! $report->reachable) {
                $this->line("{$mark} <options=bold>{$name}</><fg=red>".strtok((string) $report->error, "\n").'</>');

                continue;
            }
            $problems = array_filter($report->results, fn ($r) => in_array($r->status, [Status::Fail, Status::Warn], true));
            if ($problems === []) {
                $this->line("{$mark} <options=bold>{$name}</><fg=gray>all {$report->count(Status::Ok)} checks ok</>");

                continue;
            }
            $check = array_key_first(array_filter($problems, fn ($r) => $r->status === $worst));
            $more = array_filter([
                ($f = $report->count(Status::Fail) - ($worst === Status::Fail ? 1 : 0)) > 0 ? "{$f} more failed" : null,
                ($w = $report->count(Status::Warn) - ($worst === Status::Warn ? 1 : 0)) > 0 ? "{$w} ".($worst === Status::Warn ? 'more ' : '').'warning'.($w > 1 ? 's' : '') : null,
            ]);
            $this->line(sprintf(
                '%s <options=bold>%s</>%-13s <fg=%s>%s</>%s',
                $mark, $name, $check, $worst->color(), $problems[$check]->message,
                $more ? '  <fg=gray>(+'.implode(', ', $more).')</>' : '',
            ));
        }

        $count = fn (Status $s) => count(array_filter($reports, fn ($r) => $r->worst() === $s));
        $this->newLine();
        if ($shown === 0) {
            $this->line('<fg=green>No server has a warning or failure.</>');
        }
        $this->line(implode(' · ', array_filter([
            '<fg=green>'.$count(Status::Ok).' ok</>',
            $count(Status::Warn) ? '<fg=yellow>'.$count(Status::Warn).' with warnings</>' : null,
            $count(Status::Fail) ? '<fg=red>'.$count(Status::Fail).' failing</>' : null,
        ])).' <fg=gray>(health --server=NAME shows every check on one server)</>');
    }
}
