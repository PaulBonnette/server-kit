<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Links\Allowed;
use PaulBonnette\ServerKit\Links\Crawler;
use PaulBonnette\ServerKit\Links\Report;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\BasicAuth;

/**
 * Every link on each site, followed from this computer the way a visitor would:
 * the pages in the sitemap and every page they link to, with the pictures,
 * scripts and stylesheets they load. Too many requests for health, which runs
 * often: run this after a deploy, or once a week.
 */
class LinksCommand extends Command
{
    use Targets;

    protected $signature = 'server:links
        {servers?* : Shortcut for --server (names or tags)}
        {--server=* : Server names or tags, repeatable or comma-separated (default: every server with a domain)}
        {--tag=* : Only servers with this tag}
        {--allow=* : Let this address on your site be broken (/old-post): no longer reported by health and links}
        {--disallow=* : Report it again}
        {--external : Also check links to other sites (one request each)}
        {--max=500 : Read at most this many pages per site}
        {--json : Print the results as JSON}';

    protected $description = 'Check every link on each site: pages, pictures, scripts (--external: other sites too)';

    public function handle(ServerRepository $repository): int
    {
        Warning::show($this);

        $sites = [];
        foreach ($repository->select($this->targets('servers'), $this->listOption('tag')) as $server) {
            if ($server->url !== null) {
                $sites[rtrim($server->url, '/')] ??= $server;
            }
        }
        if ($sites === []) {
            $this->components->warn('No server has a domain: composer server edit NAME --url=example.com');

            return self::FAILURE;
        }

        $allow = $this->listOption('allow');
        $disallow = $this->listOption('disallow');
        if ($allow !== [] || $disallow !== []) {
            if (count($sites) > 1) {
                $this->components->error('Say which site: composer server links NAME '.implode(' ', [...array_map(fn ($p) => "--allow={$p}", $allow), ...array_map(fn ($p) => "--disallow={$p}", $disallow)]));

                return self::FAILURE;
            }
            $server = array_values($sites)[0];
            Allowed::change($server, $allow, $disallow);
            $now = Allowed::all($server);
            $this->components->info('Saved in config/server-kit-links.json. Allowed to be broken: '.($now === [] ? 'none' : implode(', ', $now)).'. Commit it with your project.');

            return self::SUCCESS;
        }

        $reports = [];
        foreach ($sites as $url => $server) {
            $name = $server->name;
            if (! $this->option('json')) {
                $this->line("<fg=gray>Following every link on {$url} ({$name})…</>");
            }
            $reports[$name] = (new Crawler($url, (bool) $this->option('external'), max(1, (int) $this->option('max')), auth: BasicAuth::credentials($server)))->crawl();
            $reports[$name]->allow(fn (string $path) => Allowed::has($server, $path));
        }

        if ($this->option('json')) {
            $this->line(json_encode(array_map(fn (Report $r) => $r->toArray(), $reports), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            foreach ($reports as $name => $report) {
                $this->render($name, $report);
            }
        }

        foreach ($reports as $report) {
            if ($report->broken() !== []) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function render(string $name, Report $report): void
    {
        $broken = $report->broken();
        $doubtful = $report->doubtful();

        $this->newLine();
        $mark = $broken ? '<fg=red>✗</>' : ($doubtful ? '<fg=yellow>!</>' : '<fg=green>✓</>');
        $this->line(sprintf(
            '%s <options=bold>%s</>  <fg=gray>%s</>  %d page%s read · %d different link%s checked',
            $mark, $name, $report->site, $report->pages, $report->pages === 1 ? '' : 's', count($report->status), count($report->status) === 1 ? '' : 's',
        ));
        if ($report->stoppedEarly) {
            $this->line("    <fg=yellow>! stopped after {$report->pages} pages: --max=N reads more</>");
        }

        foreach ($broken as $url => $status) {
            $this->line(sprintf('    <fg=red>✗</> %s  <fg=red>%s</>', $report->short($url), $status ?: ($report->errors[$url] ?? 'no answer')));
            $this->from($report, $url);
        }
        foreach ($doubtful as $url => $status) {
            $answer = $status ?: ($report->errors[$url] ?? 'no answer');
            $this->line("    <fg=yellow>!</> {$url}  <fg=yellow>{$answer}</> <fg=gray>(the site may only be refusing automated visits: open it to check)</>");
            $this->from($report, $url);
        }

        if ($report->allowed > 0) {
            $this->line("    <fg=gray>{$report->allowed} broken, allowed in config/server-kit-links.json</>");
        }
        if ($broken === [] && $doubtful === []) {
            $this->line('    <fg=green>every link works</>'.($this->option('external') ? '' : ' <fg=gray>(--external checks links to other sites too)</>'));
        }
    }

    private function from(Report $report, string $url): void
    {
        $pages = $report->linkedFrom($url);
        if ($pages === []) {
            $this->line('        <fg=gray>listed in the sitemap</>');

            return;
        }
        $more = count($pages) > 5 ? ' and '.(count($pages) - 5).' more' : '';
        $this->line('        <fg=gray>linked from '.implode(', ', array_slice($pages, 0, 5)).$more.'</>');
    }
}
