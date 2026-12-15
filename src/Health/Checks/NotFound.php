<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * The last 24 hours of "404 Not Found" in Caddy's access log: how many, and the
 * addresses asked for most. Most are bots trying their luck (/.git/config,
 * /wp-login.php) and are only reported. It warns about broken links: a 404 that
 * came from one of the site's own pages (its referrer is the site), which a
 * visitor really clicked: the same visitor loaded that page first. Crawlers
 * (the same rule as daily stats) and scanners that make up a referrer don't count.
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

        return <<<SH
        # As root: only Caddy and root can open /var/log/caddy (the log holds visitors' addresses).
        asroot test -e {$log} || { echo "log=none"; exit 0; }
        asroot python3 - {$log} 2>&1 <<'PY'
        import json, re, sys, time
        from collections import Counter
        from urllib.parse import urlsplit
        BOT = re.compile(r'bot|crawl|spider|slurp|curl|wget|python|httpx|go-http|java/|okhttp|libwww|scan|headless|monitor|uptime|preview|facebookexternalhit', re.I)
        since, total, missing, broken = time.time() - 86400, 0, Counter(), Counter()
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
                if e.get('status') != 404:
                    if e.get('status', 0) < 400:
                        loaded.add((who, urlsplit(r.get('uri', '')).path or '/'))
                    continue
                path = urlsplit(r.get('uri', '')).path or '/'
                missing[path] += 1
                h = r.get('headers') if isinstance(r.get('headers'), dict) else {}
                ref = (h.get('Referer') or [''])[0]
                host = r.get('host', '').lower()
                ua = (h.get('User-Agent') or [''])[0]
                if ref and host and ua and not BOT.search(ua) and urlsplit(ref).netloc.lower() in (host, 'www.' + host, host.removeprefix('www.')) \
                        and (who, urlsplit(ref).path or '/') in loaded:
                    broken[(path, urlsplit(ref).path or '/')] += 1
        print(f"total={total}")
        print(f"missing={sum(missing.values())}")
        print(f"paths={len(missing)}")
        for path, n in missing.most_common(5):
            print(f"top {n} {path}")
        for (path, ref), n in broken.most_common(5):
            print(f"broken {n} {path} {ref}")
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

        $top = $broken = [];
        foreach ($output->lines() as $line) {
            if (preg_match('/^top (\d+) (\S+)$/', $line, $m)) {
                $top[] = "{$m[2]} ×{$m[1]}";
            } elseif (preg_match('/^broken (\d+) (\S+) (\S+)$/', $line, $m)) {
                $broken[] = "{$m[2]} (linked from {$m[3]}, ×{$m[1]})";
            }
        }
        $missing = (int) $p['missing'];
        $summary = "{$missing} of {$p['total']} requests in 24 h were 404s ({$p['paths']} addresses)";

        if ($broken !== []) {
            return Result::warn(count($broken).' broken '.(count($broken) === 1 ? 'link' : 'links').' on your own pages: '.implode(', ', $broken), $top)
                ->withHint('Fix the link, or redirect the old address to the new one.');
        }

        return Result::ok($missing === 0 ? 'no 404s in 24 h' : $summary.'; most asked: '.implode(', ', array_slice($top, 0, 3)), $top);
    }
}
