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
}
