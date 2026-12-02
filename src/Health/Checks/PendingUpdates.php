<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Simulates `apt-get upgrade` (no root needed) and counts what would be installed.
 * Uses the package lists as last refreshed on the server (unattended-upgrades
 * refreshes them daily); the age of that refresh is reported too.
 */
class PendingUpdates extends Check
{
    public function name(): string { return 'updates'; }

    public function category(): string { return 'patches'; }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        if ! command -v apt-get >/dev/null; then echo "NO-APT"; exit 0; fi
        sim=$(apt-get -s -o Debug::NoLocking=1 dist-upgrade 2>/dev/null | grep '^Inst ')
        echo "total=$(printf '%s\n' "$sim" | grep -c '^Inst ')"
        echo "security=$(printf '%s\n' "$sim" | grep -ci 'security')"
        stamp=$(stat -c %Y /var/lib/apt/periodic/update-success-stamp /var/lib/apt/lists/partial 2>/dev/null | sort -n | tail -1)
        echo "lists=${stamp:-0}"
        echo "now=$(date +%s)"
        printf '%s\n' "$sim" | grep -i 'security' | awk '{print "pkg=" $2}' | head -20
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (str_contains($output->text, 'NO-APT')) {
            return Result::warn('no apt-get: only Debian/Ubuntu updates can be checked');
        }

        $p = $output->pairs();
        $total = (int) ($p['total'] ?? 0);
        $security = (int) ($p['security'] ?? 0);
        $details = array_values(array_map(
            fn ($l) => substr($l, 4),
            array_filter($output->lines(), fn ($l) => str_starts_with($l, 'pkg=')),
        ));

        $age = (int) ($p['now'] ?? 0) - (int) ($p['lists'] ?? 0);
        $stale = ($p['lists'] ?? '0') !== '0' && $age > 3 * 86400 ? ' (package lists '.self::ago($age).')' : '';

        $maxSecurity = (int) $server->setting('standards.updates.max_pending_security', 0);
        $maxTotal = (int) $server->setting('standards.updates.max_pending', 20);

        if ($security > $maxSecurity) {
            return Result::fail("{$security} security updates pending ({$total} total){$stale}", $details);
        }
        if ($total > $maxTotal) {
            return Result::warn("{$total} updates pending{$stale}");
        }
        if ($stale !== '') {
            return Result::warn("package lists not refreshed{$stale}");
        }

        return Result::ok($total === 0 ? 'up to date' : "{$total} pending, none security");
    }
}
