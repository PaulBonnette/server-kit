<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Probes;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Links\PageLinks;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * The last 24 hours of "404 Not Found" in Caddy's access log: how many, and the
 * addresses asked for most. Most are bots trying their luck (/.git/config,
 * /wp-login.php) and are only reported. It warns about broken links: a 404 that
 * says it came from one of the site's own pages, from a visitor who loaded that
 * page, when the page really links there (the page is read to see). When it
 * doesn't, someone made the referrer up, and it's no link to fix.
 *
 * It also counts attack attempts (requests for the addresses in Probes), and
 * fails when one of those was answered with 200 and is still served.
 */
class NotFound extends Check
{
    public function name(): string { return 'not-found'; }

    public function category(): string { return 'web'; }

    public function applies(Server $server): bool
    {
        return Provision::hasStats($server);
    }

    public function advice(Server $server): ?string
    {
        return "Fix the link, or redirect the old address to the new one";
    }

    public function command(Server $server): ?string
    {
        $log = self::arg('/var/log/caddy/access.log');
        $list = Probes::argument($server);
        $python = Probes::PYTHON;

        return <<<SH
        # As root: only Caddy and root can open /var/log/caddy (the log holds visitors' addresses).
        asroot test -e {$log} || { echo "log=none"; exit 0; }
        asroot python3 - {$log} {$list} 2>&1 <<'PY'
        import json, re, sys, time
        from collections import Counter
        EVIL = set(json.loads(sys.argv[2]))

        SH.$python."\n".<<<'SH'
        BOT = re.compile(r'bot|crawl|spider|slurp|curl|wget|python|httpx|go-http|java/|okhttp|libwww|scan|headless|monitor|uptime|preview|facebookexternalhit', re.I)
        since, total, missing, broken = time.time() - 86400, 0, Counter(), Counter()
        attempts, attackers, served = 0, set(), Counter()
        loaded = set()   # (address, path) of pages loaded, so a click from them is real
        with open(sys.argv[1], errors='replace') as f:
            for line in f:
                try:
                    e = json.loads(line)
                except ValueError:
                    continue
                if e.get('ts', 0) < since:
                    continue
                total += 1
                r = e.get('request', {})
                who = r.get('client_ip') or r.get('remote_ip') or ''
                h = r.get('headers') if isinstance(r.get('headers'), dict) else {}
                ua = (h.get('User-Agent') or [''])[0]
                status = e.get('status', 0)
                path = path_of(r.get('uri', ''))
                attack = evil(path) is not None
                if attack and status in (200, 206):
                    served[path] += 1
                elif attack and status >= 400 and not ua.startswith('server-kit '):   # not health's own questions
                    attempts += 1
                    attackers.add(who)
                if status != 404:
                    if status < 400:
                        loaded.add((who, path))
                    continue
                missing[path] += 1
                ref = (h.get('Referer') or [''])[0]
                host = r.get('host', '').lower()
                if not attack and ref and host and ua and not BOT.search(ua) and urlsplit(ref).netloc.lower() in (host, 'www.' + host, host.removeprefix('www.')) \
                        and (who, path_of(ref)) in loaded:
                    broken[(path, path_of(ref))] += 1
        print(f"total={total}")
        print(f"missing={sum(missing.values())}")
        print(f"paths={len(missing)}")
        print(f"attempts={attempts}")
        print(f"attackers={len(attackers)}")
        for path, n in missing.most_common(5):
            print(f"top {n} {shown(path)}")
        for path, n in served.most_common(20):
            print(f"served {n} {shown(path)}")
        # Only said to be linked: evaluate() reads those pages to see.
        for (path, ref), n in broken.most_common(200):
            print(f"broken {n} {shown(path)} {shown(ref)}")
        PY
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output === null || $output->needsSudo()) {
            return Result::skip("can't read the access log without sudo");
        }
        $p = $output->pairs();
        if (($p['log'] ?? '') === 'none') {
            return Result::skip('no access log yet');
        }
        if (! isset($p['missing'])) {
            return Result::warn("couldn't read the access log", $output->lines());
        }

        $top = $said = $served = [];
        foreach ($output->lines() as $line) {
            if (preg_match('/^top (\d+) (\S+)$/', $line, $m)) {
                $top[] = "{$m[2]} ×{$m[1]}";
            } elseif (preg_match('/^served \d+ (\S+)$/', $line, $m)) {
                $served[] = $m[1];
            } elseif (preg_match('/^broken (\d+) (\S+) (\S+)$/', $line, $m)) {
                $said[] = [$m[2], $m[3], $m[1]];
            }
        }
        $missing = (int) $p['missing'];
        $attempts = (int) ($p['attempts'] ?? 0);
        $attackers = (int) ($p['attackers'] ?? 0);

        $results = [];
        if ($served !== [] && $server->url !== null) {
            $results[] = $this->served($server, $served);
        }

        $broken = [];
        $unlinked = $unread = 0;
        foreach (PageLinks::check($server, array_map(fn ($s) => [$s[0], $s[1]], $said)) as $i => $linked) {
            match ($linked) {
                true => $broken[] = "{$said[$i][0]} (linked from {$said[$i][1]}, ×{$said[$i][2]})",
                false => $unlinked++,
                null => $unread++,
            };
        }
        if ($broken !== []) {
            $results[] = Result::warn(count($broken).' broken '.(count($broken) === 1 ? 'link' : 'links').' on your own pages: '
                .implode(', ', array_slice($broken, 0, 5)).(count($broken) > 5 ? ' and '.(count($broken) - 5).' more' : ''), $top)
                ->withHint('Fix the link, or redirect the old address to the new one.');
        }

        $summary = $missing === 0 ? 'no 404s in 24 h'
            : "{$missing} of {$p['total']} requests in 24 h were 404s ({$p['paths']} addresses); most asked: ".implode(', ', array_slice($top, 0, 3));
        if ($attempts > 0) {
            $summary .= "; {$attempts} attack ".($attempts === 1 ? 'attempt' : 'attempts')." from {$attackers} ".($attackers === 1 ? 'address' : 'addresses').', refused';
        }
        if ($unlinked > 0) {
            $summary .= "; {$unlinked} missing ".($unlinked === 1 ? 'address claims' : 'addresses claim')." a link on your pages that isn't there (review: composer server probes {$server->name})";
        }
        if ($unread > 0) {
            $summary .= "; {$unread} possible broken ".($unread === 1 ? 'link' : 'links')." couldn't be checked, as the page didn't open without a login (composer server links {$server->name})";
        }

        return Result::worst(array_filter($results), $summary)->status === Status::Ok ? Result::ok($summary, $top) : Result::worst(array_filter($results));
    }

    /** Addresses from the list that got a 200 in the log: still open, taken away since, or nothing to worry about. */
    private function served(Server $server, array $paths): ?Result
    {
        ['open' => $open, 'gone' => $gone] = Probes::ask($server, $paths);
        if ($open !== []) {
            return Result::fail('attackers got an answer from '.implode(', ', $open).', and it is still served', $open)
                ->withHint("Take it off the site, and change any password or key in it: it may already be copied. If it is meant to be public: composer server probes {$server->name} --harmless=".Probes::match($open[0], Probes::for($server)));
        }
        if ($gone !== []) {
            return Result::warn(implode(', ', $gone).' was served in the last 24 h (it is gone now)', $gone)
                ->withHint('If it held passwords or keys, change them: it may already be copied.');
        }

        return null;   // behind a login now, or the site answers 200 for everything
    }
}
