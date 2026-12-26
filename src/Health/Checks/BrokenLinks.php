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
 * Broken links on the site's own pages, from two places: what the nightly sitemap:generate found, which visits every
 * page (storage/app/broken-links.json, see SitemapSetup), and the last 24 hours of Caddy's access log: a 404 that says
 * it came from one of the pages, from a visitor who loaded that page. Each is looked at again before it is reported:
 * the page must still link there (scanners make referrers up) and the address must still fail, so a repair shows at
 * once. Those the project allows (composer server links NAME --allow=/address) aren't shown.
 */
class BrokenLinks extends Check
{
    public function name(): string
    {
        return 'broken-links';
    }

    public function category(): string
    {
        return 'web';
    }

    public function applies(Server $server): bool
    {
        return Provision::hasStats($server) || self::nightly($server);
    }

    public function advice(Server $server): ?string
    {
        return "Fix the link, or redirect the old address to the new one. If it may stay broken: composer server links {$server->name} --allow=/address";
    }

    /** A Laravel site that can have the nightly list. */
    private static function nightly(Server $server): bool
    {
        return $server->app === 'laravel' && $server->path !== null && $server->url !== null;
    }

    public function command(Server $server): ?string
    {
        $path = self::arg((string) $server->path);
        $nightly = ! self::nightly($server) ? '' : <<<SH
        d={$path}; if asroot test -d "\$d/current"; then d="\$d/current"; fi
        if asroot test -f "\$d/storage/app/broken-links.json"; then echo "nightly=\$(asroot head -c 200000 "\$d/storage/app/broken-links.json" | tr -d '\n')"; fi

        SH;

        return $nightly.(Provision::hasStats($server) ? $this->log($server) : 'echo "log=none"');
    }

    /** What visitors ran into: read from Caddy's access log. */
    private function log(Server $server): string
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
        [$found, $visited] = self::found($server, $p['nightly'] ?? null);
        if (($p['log'] ?? '') === 'none' && $visited === '') {
            return Result::skip('nothing to read yet: no visitors\' log, and no list from the nightly sitemap job');
        }
        if (! isset($p['total']) && ($p['log'] ?? '') !== 'none') {
            return Result::warn("couldn't read the access log", array_values(array_filter($output->lines(), fn ($l) => ! str_starts_with($l, 'nightly='))))
                ->withHint("See why: composer server run {$server->name} -- sudo tail -n 1 /var/log/caddy/access.log");
        }

        // [address, page that links to it, whether the nightly job saw it]
        $said = $found;
        foreach ($output->lines() as $line) {
            if (preg_match('/^broken \d+ (\S+) (\S+)$/', $line, $m)) {
                $said[] = [$m[1], $m[2], false];
            }
        }
        $said = array_values(array_filter($said, fn ($s) => ! Allowed::has($server, self::path($s[0]))));
        $linked = PageLinks::check($server, array_map(fn ($s) => [self::path($s[0]), $s[1]], $said));
        // The nightly job read the page itself, so when that can't be read now its word stands.
        $still = array_keys(array_filter($linked, fn ($is, $i) => $is === true || ($is === null && $said[$i][2]), ARRAY_FILTER_USE_BOTH));
        $unread = count(array_filter($linked, fn ($is, $i) => $is === null && ! $said[$i][2], ARRAY_FILTER_USE_BOTH));
        $works = PageLinks::working($server, array_values(array_unique(array_map(fn ($i) => $said[$i][0], $still))));

        $broken = [];
        foreach ($still as $i) {
            if (! in_array($said[$i][0], $works, true)) {
                $broken[$said[$i][0]][$said[$i][1]] = $said[$i][1];
            }
        }
        if ($broken !== []) {
            $list = array_map(fn ($path, $pages) => "{$path} (on ".implode(', ', $pages).')', array_keys($broken), $broken);
            $allow = self::path((string) array_key_first($broken));
            $allow = preg_match('~^[\w./%@+-]+$~D', $allow) === 1 ? $allow : escapeshellarg($allow);

            return Result::fail(implode(', ', array_slice($list, 0, 5)).(count($list) > 5 ? ' and '.(count($list) - 5).' more' : ''), $list)
                ->withHint('Fix the link, or redirect the old address to the new one. If it may stay broken: composer server links '.$server->name.' --allow='.$allow);
        }
        $notes = array_filter([$visited, $unread > 0 ? "{$unread} couldn't be checked: the page needs a login" : '']);

        return Result::ok('none'.($notes === [] ? '' : ' ('.implode('; ', $notes).')'));
    }

    /**
     * The nightly list, or nothing when there is none or it is too old to go by (sitemap says so then).
     *
     * @return array{0: list<array{0: string, 1: string, 2: bool}>, 1: string} the links, and "103 pages visited 5h ago"
     */
    private static function found(Server $server, ?string $json): array
    {
        $data = json_decode((string) $json, true);
        if (! is_array($data) || ! is_int($data['checked'] ?? null) || ! is_array($data['broken'] ?? null)) {
            return [[], ''];
        }
        $hours = intdiv(max(0, time() - $data['checked']), 3600);
        if ($hours >= 24 * max(1, (int) $server->setting('app.sitemap_days', 7))) {
            return [[], ''];
        }
        $links = [];
        foreach ($data['broken'] as $link) {
            $url = is_array($link) ? self::address($link['url'] ?? null) : null;
            if ($url !== null) {
                $links[] = [$url, self::address($link['page'] ?? null) ?? '/', true];
            }
        }
        $pages = (int) ($data['pages'] ?? 0);

        return [$links, "{$pages} ".($pages === 1 ? 'page' : 'pages').' visited '.($hours < 48 ? "{$hours}h ago" : intdiv($hours, 24).' days ago')];
    }

    /** /page?x=1, from a whole address; anything that can't be shown safely is written as %xx. */
    private static function address(mixed $url): ?string
    {
        if (! is_string($url) || ! is_array($parts = parse_url($url)) || ! isset($parts['host'])) {
            return null;
        }

        return (string) preg_replace_callback('/[^\x21-\x7e]|[<>"\'\\\\]/', fn ($m) => rawurlencode($m[0]), ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : ''));
    }

    private static function path(string $address): string
    {
        return explode('?', $address, 2)[0];
    }
}
