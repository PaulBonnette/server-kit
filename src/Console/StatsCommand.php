<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Ssh\SshError;
use PaulBonnette\ServerKit\Stats\Trend;
use Symfony\Component\Process\Process;

use function Laravel\Prompts\select;

/**
 * Visitors and traffic from the site's access log, with GoAccess on the server:
 * a live report in this terminal, or an HTML report copied to this computer.
 * Addresses are anonymized in the report (the log itself keeps them a few days).
 * Nothing goes to an outside service.
 */
class StatsCommand extends Command
{
    use FirstServer;
    use Targets;

    public const LOG = '/var/log/caddy/access.log';

    /**
     * Caddy's JSON access log for GoAccess. Its built-in CADDY format reads
     * client_ip, which Caddy only writes from 2.7 on; remote_ip is in every version.
     */
    public const FORMAT = '{"ts":"%x.%^","request":{"remote_ip":"%h","proto":"%H","method":"%m","host":"%v","uri":"%U","headers":{"User-Agent":["%u"],"Referer":["%R"]},"tls":{"cipher_suite":"%k","proto":"%K"}},"duration":"%T","size":"%b","status":"%s","resp_headers":{"Content-Type":["%M"]}}';

    protected $signature = 'server:stats
        {name? : Shortcut for --server}
        {--server= : Server name (asks if left out)}
        {--html : Write an HTML report and copy it to this computer, instead of the live terminal view}
        {--days= : Only the last N days}
        {--trend : Visitors by week from the daily summaries, kept for good (no addresses)}
        {--by=week : With --trend: week or month}';

    protected $description = 'Show visitors and traffic from the site\'s access log (GoAccess, on the server)';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $all = $servers->all();
        if ($all === []) {
            $this->components->error('No servers configured. Add SERVER_KIT_1_ALIAS, SERVER_KIT_1_HOST and SERVER_KIT_1_USER to .env.');

            return self::FAILURE;
        }
        $name = $this->target('name') ?? (count($all) === 1
            ? self::onlyServer($this, $all)
            : select('Which server?', array_combine(array_keys($all), array_map(fn ($s) => "{$s->name}  ({$s->destination()}, {$s->type})", $all))));
        $server = $servers->find($name);

        if (Provision::webServer($server) === 'nginx') {
            $this->components->warn("{$server->name} runs nginx, and stats read Caddy's access log: they aren't available for nginx servers yet.");

            return self::FAILURE;
        }

        $days = $this->option('days');
        if ($days !== null && (! ctype_digit((string) $days) || (int) $days < 1)) {
            $this->components->error('--days must be a whole number of days, 1 or more.');

            return self::FAILURE;
        }

        if ($this->option('trend')) {
            return $this->trend($server, $ssh);
        }

        $state = $ssh->script($server, self::probe(), 60);
        $state->run();
        $p = self::pairs($state->getOutput());
        if (! $state->isSuccessful() && $p === []) {
            $this->components->error(SshError::explain($server, $state->getErrorOutput()));

            return self::FAILURE;
        }
        if (($p['log'] ?? '') !== 'yes') {
            $this->components->warn(Provision::accessLogDays($server) === null
                ? "{$server->name} has no access log: app.access_log is null in config/server-kit.php."
                : "{$server->name} has no access log yet. Deploy once to turn it on (composer server deploy {$server->name}); stats start from then.");

            return self::FAILURE;
        }
        if (($p['goaccess'] ?? '') !== 'yes') {
            if (! $this->input->isInteractive()) {   // -n is not a yes
                $this->components->error("GoAccess (the report maker) isn't on {$server->name}, and nobody to ask. Install it: composer server stats --server={$server->name}  (without -n)");

                return self::FAILURE;
            }
            if (! $this->confirm("GoAccess (the report maker) isn't on {$server->name}: setup installs it, but this server was set up before that. Install it now from Ubuntu's packages?", true)) {
                return self::FAILURE;
            }
            $install = $ssh->script($server, self::install(), 600);
            $install->run();
            if (! $install->isSuccessful()) {
                $this->components->error('Installing GoAccess failed: '.trim(collect(preg_split('/\R/', $install->getErrorOutput().$install->getOutput()))->filter()->last() ?? ''));

                return self::FAILURE;
            }
            $this->components->info('GoAccess installed.');
        }

        $days = $days === null ? null : (int) $days;
        $this->line('<fg=gray>From '.self::LOG.' on '.$server->name.(isset($p['since']) ? " (since {$p['since']})" : '').', visitor addresses anonymized'.($days ? ", last {$days} days" : '').'.</>');

        if (! $this->option('html')) {
            $this->line('<fg=gray>q quits.</>');

            return $ssh->interactive($server, self::report($days, false));
        }

        $html = $ssh->script($server, self::report($days, true), 300);
        $html->run();
        if (! $html->isSuccessful() || ! str_contains($html->getOutput(), '<html')) {
            $this->components->error('GoAccess failed: '.trim(collect(preg_split('/\R/', $html->getErrorOutput()))->filter()->last() ?? ''));

            return self::FAILURE;
        }
        $file = $this->laravel->storagePath('app/server-kit/stats-'.$server->name.'-'.LocalTime::date('Y-m-d-His').'.html');
        @mkdir(dirname($file), 0700, true);
        file_put_contents($file, $html->getOutput());
        $this->components->info("Report saved: {$file}");
        $this->open($file);

        return self::SUCCESS;
    }

    /** The daily summaries by week or month, then the latest period's top pages and referrers. */
    private function trend(Server $server, Ssh $ssh): int
    {
        $by = (string) $this->option('by');
        if (! in_array($by, ['week', 'month'], true)) {
            $this->components->error('--by must be week or month.');

            return self::FAILURE;
        }
        $read = $ssh->script($server, 'sudo -n cat '.escapeshellarg(Provision::STATS_SUMMARY).' 2>/dev/null || echo missing=yes', 60);
        $read->run();
        if (! $read->isSuccessful()) {
            $this->components->error(SshError::explain($server, $read->getErrorOutput()));

            return self::FAILURE;
        }
        $periods = Trend::periods(Trend::parse($read->getOutput()), $by);
        if ($periods === []) {
            $this->components->warn(str_contains($read->getOutput(), 'missing=yes')
                ? "No daily summaries on {$server->name} yet: setup adds them (composer server setup {$server->name} --no-upgrade), then each finished day is added just after midnight UTC."
                : "No finished day on {$server->name} yet: each day is added just after midnight UTC.");

            return self::FAILURE;
        }

        $periods = array_slice($periods, -12);
        $this->line('<fg=gray>Daily summaries on '.$server->name.', by '.$by.' (UTC). A period\'s visitors add up its days: someone who comes on 3 days counts 3 times. Change: visitors a day, against the '.$by.' before.</>');
        $this->table(
            [$by === 'week' ? 'week of' : 'month', 'days', 'visitors', 'a day', 'page views', 'data', '404s', 'attacks', 'bots', 'change'],
            array_map(fn (array $p) => [
                $p['period'],
                $p['days'],
                number_format($p['visitors']),
                number_format($p['per_day'], 1),
                number_format($p['page_views']),
                Trend::bytes($p['bytes']),
                number_format($p['not_found']),
                $p['attacks'] === null ? '–' : number_format($p['attacks']),
                number_format($p['bot_requests']),
                $p['change'] === null ? '' : ($p['change'] >= 0 ? '+' : '').round($p['change']).'%',
            ], $periods),
        );

        $last = end($periods);
        foreach (['pages' => 'Top pages', 'referrers' => 'Top referrers', 'attack_paths' => 'Top attacks'] as $list => $title) {
            if ($last[$list] !== []) {
                $top = array_slice($last[$list], 0, 5, true);
                $this->line("<options=bold>{$title}</>, {$by} of {$last['period']}: ".implode(', ', array_map(fn ($name, $count) => "{$name} ({$count})", array_keys($top), $top)));
            }
        }

        if ($last['attacks'] === null) {
            $this->line("<fg=gray>Attacks aren't counted yet: composer server setup {$server->name} --no-upgrade  (starts it, for the days after)</>");
        }

        return self::SUCCESS;
    }

    /** Read-only: is there a log, is GoAccess installed, and from when the log goes back. */
    public static function probe(): string
    {
        $log = self::LOG;

        return <<<SH
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        if asroot test -s {$log}; then echo "log=yes"; else echo "log=no"; fi
        command -v goaccess >/dev/null && echo "goaccess=yes" || echo "goaccess=no"
        ts=\$(asroot sh -c 'for f in \$(ls -tr {$log}*); do zcat -f "\$f" | head -1; break; done' 2>/dev/null | sed -n 's/.*"ts":\\([0-9]*\\).*/\\1/p')
        [ -n "\$ts" ] && echo "since=\$(date -u -d "@\$ts" '+%Y-%m-%d')"
        exit 0
        SH;
    }

    public static function install(): string
    {
        return Provision::goaccess();
    }

    /** GoAccess over the log and its rolled copies; HTML on stdout, or the live terminal view. */
    public static function report(?int $days, bool $html): string
    {
        $log = self::LOG;
        $options = '--log-format='.escapeshellarg(self::FORMAT).' --date-format=%s --time-format=%s --anonymize-ip --no-global-config'.($days ? " --keep-last={$days}" : '');
        $read = "sudo -n sh -c 'zcat -f {$log}*'";

        return $html
            ? "set -e\nout=\$(mktemp --suffix=.html)\n{$read} | goaccess - {$options} --no-progress -o \"\$out\" >/dev/null\ncat \"\$out\"\nrm -f \"\$out\"\n"
            : "{$read} | goaccess - {$options}";
    }

    /** @return array<string, string> */
    private static function pairs(string $out): array
    {
        $pairs = [];
        foreach (preg_split('/\R/', $out) as $line) {
            if (preg_match('/^(\w+)=(.*)$/', $line, $m)) {
                $pairs[$m[1]] = $m[2];
            }
        }

        return $pairs;
    }

    /** Open the report in a browser when this computer has a way to (WSL, Linux desktop, macOS). */
    private function open(string $file): void
    {
        foreach ([['wslview', $file], ['xdg-open', $file], ['open', $file]] as $command) {
            $which = new Process(['sh', '-c', 'command -v '.escapeshellarg($command[0])]);
            $which->run();
            if ($which->isSuccessful() && trim($which->getOutput()) !== '' && ($command[0] !== 'xdg-open' || getenv('DISPLAY') || getenv('WAYLAND_DISPLAY'))) {
                (new Process($command))->run();

                return;
            }
        }
        if (getenv('WSL_DISTRO_NAME')) {
            $win = new Process(['wslpath', '-w', $file]);
            $win->run();
            if ($win->isSuccessful()) {
                (new Process(['explorer.exe', trim($win->getOutput())]))->run();
            }
        }
    }
}
