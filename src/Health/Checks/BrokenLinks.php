<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Probes;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Links\Allowed;
use PaulBonnette\ServerKit\Links\PageLinks;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * Broken links on the site's own pages, from the last 24 hours of Caddy's access log: a 404
 * that says it came from one of them, from a visitor who loaded that page, when the page
 * really links there (it is read to see; scanners make referrers up). Those the project
 * allows (composer server links NAME --allow=/address) aren't shown.
 */
class BrokenLinks extends Check
{
    public function name(): string { return 'broken-links'; }

    public function category(): string { return 'web'; }

    public function applies(Server $server): bool
    {
        return Provision::hasStats($server);
    }

    public function advice(Server $server): ?string
    {
        return "Fix the link, or redirect the old address to the new one. If it may stay broken: composer server links {$server->name} --allow=/address";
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
        since, total, broken = time.time() - 86400, 0, Counter()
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
                if status != 404:
                    if status < 400:
                        loaded.add((who, path))
                    continue
                ref = (h.get('Referer') or [''])[0]
                host = r.get('host', '').lower()
                if evil(path) is None and ref and host and ua and not BOT.search(ua) and urlsplit(ref).netloc.lower() in (host, 'www.' + host, host.removeprefix('www.')) \
                        and (who, path_of(ref)) in loaded:
                    broken[(path, path_of(ref))] += 1
        print(f"total={total}")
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
        if (! isset($p['total'])) {
            return Result::warn("couldn't read the access log", $output->lines())
                ->withHint("See why: composer server run {$server->name} -- sudo tail -n 1 /var/log/caddy/access.log");
        }

        $said = [];
        foreach ($output->lines() as $line) {
            if (preg_match('/^broken \d+ (\S+) (\S+)$/', $line, $m) && ! Allowed::has($server, $m[1])) {
                $said[] = [$m[1], $m[2]];
            }
        }
        $broken = [];
        $unread = 0;
        foreach (PageLinks::check($server, $said) as $i => $linked) {
            if ($linked === true) {
                $broken[$said[$i][0]][] = $said[$i][1];
            }
            $unread += $linked === null ? 1 : 0;
        }
        if ($broken !== []) {
            $list = array_map(fn ($path, $pages) => "{$path} (on ".implode(', ', $pages).')', array_keys($broken), $broken);

            return Result::warn(implode(', ', array_slice($list, 0, 5)).(count($list) > 5 ? ' and '.(count($list) - 5).' more' : ''), $list)
                ->withHint('Fix the link, or redirect the old address to the new one. If it may stay broken: composer server links '.$server->name.' --allow='.array_key_first($broken));
        }

        return Result::ok('none'.($unread > 0 ? " ({$unread} couldn't be checked: the page needs a login)" : ''));
    }
}
