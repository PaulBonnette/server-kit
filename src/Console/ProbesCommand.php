<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use PaulBonnette\ServerKit\Health\Probes;
use PaulBonnette\ServerKit\Links\PageLinks;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Ssh\SshError;

use function Laravel\Prompts\multiselect;

/**
 * Who is trying the door: requests for addresses on the attack list (Probes), and the missing
 * addresses that aren't on it yet, for you to judge. Those marked evil are checked by health
 * from then on (never served) and counted as attacks; those marked harmless aren't shown again.
 * The decisions go into the project's config/server-kit-probes.json. Reads the whole log that is
 * kept (14 days); no visitor's address leaves the server.
 */
class ProbesCommand extends Command
{
    use FirstServer;
    use Targets;

    protected $signature = 'server:probes
        {name? : Shortcut for --server}
        {--server= : Server name (asks if left out)}
        {--evil=* : Put these addresses on the attack list, repeatable or comma-separated (/api/config)}
        {--harmless=* : Never treat these as an attack, nor show them here again}
        {--limit=20 : Show at most this many of each}
        {--json : Print what was found as JSON, and ask nothing}';

    protected $description = 'Show attack attempts on the site, and review missing addresses that may be more of them';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);
        $server = $this->oneServer($servers, 'name');
        if ($server === null) {
            return self::FAILURE;
        }

        $evil = $this->listOption('evil');
        $harmless = $this->listOption('harmless');
        if ($evil !== [] || $harmless !== []) {
            return $this->decide($server, $evil, $harmless);
        }

        if (! Provision::hasStats($server)) {
            $this->components->warn("{$server->name} has no Caddy access log to read (Laravel sites on Caddy have one, unless app.access_log is null). Its attack list still works: composer server probes {$server->name} --evil=/address");

            return self::FAILURE;
        }
        $limit = max(1, (int) $this->option('limit'));
        $read = $ssh->script($server, self::script($server), 180);
        $read->run();
        if (! $read->isSuccessful()) {
            $this->components->error(SshError::explain($server, $read->getErrorOutput()));

            return self::FAILURE;
        }
        $found = json_decode(trim($read->getOutput()), true);
        if (! is_array($found)) {
            $this->components->warn(trim($read->getOutput()) === 'log=none'
                ? "{$server->name} has no access log yet. Deploy once to turn it on: composer server deploy {$server->name}"
                : "Couldn't read the access log on {$server->name}: ".mb_substr(trim($read->getOutput()), 0, 300));

            return self::FAILURE;
        }

        // An address a page really links to is a broken link, not a probe.
        $new = $found['new'];
        $broken = [];
        $said = array_filter($new, fn ($n) => $n['from'] !== null);
        foreach (array_combine(array_keys($said), PageLinks::check($server, array_values(array_map(fn ($n) => [$n['path'], $n['from']], $said)))) as $i => $linked) {
            if ($linked === true) {
                $broken[] = $new[$i];
                unset($new[$i]);
            }
        }
        $decided = Probes::decisions($server);
        $new = array_slice(array_values(array_filter($new, fn ($n) => ! isset($decided[$n['path']]))), 0, $limit);

        if ($this->option('json')) {
            $this->line((string) json_encode(['days' => $found['days'], 'attempts' => $found['attempts'], 'attackers' => $found['attackers'],
                'known' => array_slice($found['known'], 0, $limit), 'to_review' => $new, 'broken_links' => $broken], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line(sprintf('<options=bold>%s</>: %s attack attempts from %s addresses in the last %s days of its log.',
            $server->name, number_format($found['attempts']), number_format($found['attackers']), $found['days']));
        if ($found['known'] !== []) {
            $this->table(['asked for', 'times', 'by'], array_map(fn ($k) => [$k['path'], $k['times'], $k['visitors']], array_slice($found['known'], 0, $limit)));
        }
        foreach ($broken as $b) {
            $this->line("  <fg=yellow>!</> {$b['path']} is a broken link on {$b['from']}: fix it there, or redirect the old address.");
        }
        if ($new === []) {
            $this->line('  <fg=green>✓</> No other missing address to review.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('<options=bold>To review:</> missing addresses not on the attack list, the likeliest attacks first.');
        $this->table(['address', 'times', 'by', 'why look'], array_map(fn ($n) => [$n['path'], $n['times'], $n['visitors'], self::why($n)], $new));

        if (! $this->input->isInteractive()) {
            $this->line("  Decide: composer server probes {$server->name} --evil=/address --harmless=/other");

            return self::SUCCESS;
        }
        // One the list can't hold (it has a character we replaced, or ends in /) is only shown.
        $choices = array_values(array_filter(array_column($new, 'path'), fn ($p) => Probes::problem($p) === null));
        if ($choices === []) {
            return self::SUCCESS;
        }
        $evil = multiselect('Which are attacks? No page of yours should ever answer there.', $choices, scroll: 12, hint: 'Space picks, Enter goes on. None is fine.');
        $rest = array_values(array_diff($choices, $evil));
        $harmless = $rest === [] ? [] : multiselect('Which are harmless? They won\'t be shown again.', $rest, scroll: 12, hint: 'The ones you leave are shown again next time.');

        return $evil === [] && $harmless === [] ? self::SUCCESS : $this->decide($server, $evil, $harmless);
    }

    /**
     * @param  list<string>  $evil
     * @param  list<string>  $harmless
     */
    private function decide(Server $server, array $evil, array $harmless): int
    {
        if (($both = array_intersect($evil, $harmless)) !== []) {
            throw new InvalidArgumentException(implode(', ', $both).' can\'t be both evil and harmless.');
        }
        $list = Probes::for($server);
        foreach ([...$evil, ...$harmless] as $path) {
            if (($problem = Probes::problem($path)) !== null) {
                throw new InvalidArgumentException($problem.'.');
            }
        }
        foreach ($harmless as $path) {
            $entry = Probes::match($path, $list);
            if ($entry !== null && $entry !== $path) {
                throw new InvalidArgumentException("{$path} is on the attack list through {$entry}, which covers everything below it. To take that off: composer server probes {$server->name} --harmless={$entry}");
            }
        }

        Probes::decide($server, array_fill_keys($evil, 'evil') + array_fill_keys($harmless, 'harmless'));
        $this->components->info('Saved in config/server-kit-probes.json: '.count($evil).' evil, '.count($harmless).' harmless. Commit it with your project.');

        $open = [];
        if ($evil !== [] && $server->url !== null) {
            ['open' => $open, 'silent' => $silent] = Probes::ask($server, $evil);
            if ($open !== []) {
                $this->components->error(implode(', ', $open).' is served right now. Take it off the site, and change any password or key in it.');
            } elseif ($silent === 0) {
                $this->line('  <fg=green>✓</> The site serves '.(count($evil) === 1 ? 'it to nobody' : 'none of them').'. Health checks that from now on.');
            }
        }
        if (Provision::hasStats($server)) {
            $this->line("  <fg=gray>The daily counts on the server follow after: composer server setup {$server->name} --no-upgrade</>");
        }

        return $open === [] ? self::SUCCESS : self::FAILURE;
    }

    private static function why(array $n): string
    {
        return implode('; ', array_filter([
            $n['hostile'] ? 'asked by an attacker' : null,
            $n['from'] !== null ? "claims a link on {$n['from']}" : null,
        ]));
    }

    /** The whole log that is kept, counted on the server: JSON, with no visitor's address in it. */
    public static function script(Server $server): string
    {
        $log = escapeshellarg(StatsCommand::LOG);
        $list = Probes::argument($server);

        return <<<SH
        asroot() { if [ "\$(id -u)" = 0 ]; then "\$@"; else sudo -n "\$@"; fi; }
        asroot test -e {$log} || { echo "log=none"; exit 0; }
        asroot python3 - {$log} {$list} <<'PY'
        import collections, glob, gzip, json, re, sys
        EVIL = set(json.loads(sys.argv[2]))

        SH.Probes::PYTHON."\n".<<<'SH'
        known, new = {}, {}
        attempts, attackers, first, last = 0, set(), None, None
        def note(where, path, who):
            n = where.setdefault(path, {'times': 0, 'who': set(), 'from': collections.Counter()})
            n['times'] += 1
            n['who'].add(who)
            return n
        for name in glob.glob(sys.argv[1] + '*'):
            with (gzip.open if name.endswith('.gz') else open)(name, 'rt', errors='replace') as f:
                for line in f:
                    try:
                        e = json.loads(line)
                    except ValueError:
                        continue
                    ts = e.get('ts')
                    if not isinstance(ts, (int, float)):
                        continue
                    first, last = min(first or ts, ts), max(last or ts, ts)
                    r = e.get('request') or {}
                    h = r.get('headers') or {}
                    status = e.get('status') or 0
                    if status < 400 or (h.get('User-Agent') or [''])[0].startswith('server-kit '):
                        continue
                    who = r.get('client_ip') or r.get('remote_ip') or ''
                    path = path_of(r.get('uri') or '/')
                    if evil(path):
                        attempts += 1
                        attackers.add(who)
                        note(known, evil(path), who)
                    elif status == 404:
                        n = note(new, path, who)
                        ref = urlsplit((h.get('Referer') or [''])[0])
                        host = (r.get('host') or '').lower().removeprefix('www.')
                        if host and ref.netloc.lower().removeprefix('www.') == host:
                            n['from'][ref.path or '/'] += 1
        def rows(d):
            out = [{'path': shown(p), 'times': n['times'], 'visitors': len(n['who']), 'hostile': bool(n['who'] & attackers),
                    'from': shown(n['from'].most_common(1)[0][0]) if n['from'] else None} for p, n in d.items()]
            return sorted(out, key=lambda n: (not n['hostile'], n['from'] is None, -n['times'], n['path']))
        print(json.dumps({'days': max(1, round(((last or 0) - (first or 0)) / 86400)), 'attempts': attempts, 'attackers': len(attackers),
            'known': sorted(rows(known), key=lambda n: -n['times'])[:200], 'new': rows(new)[:200]}))
        PY
        SH;
    }
}
