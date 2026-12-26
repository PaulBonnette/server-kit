<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Probes;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/** Part of leaked-secrets: addresses on the attack list (Probes) that someone got a 200 from in the last 24 hours. */
class AttackServed extends Check
{
    public function name(): string
    {
        return 'attack-served';
    }

    public function category(): string
    {
        return 'security';
    }

    public function applies(Server $server): bool
    {
        return Provision::hasStats($server);
    }

    public function advice(Server $server): ?string
    {
        return 'Take it off the site, and change any password or key in it';
    }

    public function command(Server $server): ?string
    {
        $log = self::arg('/var/log/caddy/access.log');
        $list = Probes::argument($server);
        $python = Probes::PYTHON;

        return <<<SH
        asroot test -e {$log} || { echo "log=none"; exit 0; }
        asroot python3 - {$log} {$list} 2>&1 <<'PY'
        import json, re, sys, time
        from collections import Counter
        EVIL = set(json.loads(sys.argv[2]))

        SH.$python."\n".<<<'SH'
        since, served = time.time() - 86400, Counter()
        with open(sys.argv[1], errors='replace') as f:
            for line in f:
                try:
                    e = json.loads(line)
                except ValueError:
                    continue
                if e.get('ts', 0) < since or e.get('status', 0) not in (200, 206):
                    continue
                path = path_of(e.get('request', {}).get('uri', ''))
                if evil(path) is not None:
                    served[path] += 1
        print("log=read")
        for path, n in served.most_common(20):
            print(f"served {n} {shown(path)}")
        PY
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output === null || $output->needsSudo() || ($output->pairs()['log'] ?? '') !== 'read' || $server->url === null) {
            return Result::skip('no access log to read');
        }
        $paths = [];
        foreach ($output->lines() as $line) {
            if (preg_match('/^served \d+ (\S+)$/', $line, $m)) {
                $paths[] = $m[1];
            }
        }

        return ($paths === [] ? null : $this->served($server, $paths)) ?? Result::ok('nothing on the attack list was served');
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
