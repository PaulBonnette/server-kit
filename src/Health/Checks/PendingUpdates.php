<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\UnattendedLog;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Simulates `apt-get upgrade` (no root needed) and counts what would be installed.
 * Uses the package lists as last refreshed on the server (unattended-upgrades
 * refreshes them daily); the age of that refresh is reported too.
 *
 * Pending security updates are judged by what the automatic runs did (their log):
 *  - the last finished run kept packages back or failed: fail
 *  - no run has finished in 30 hours: fail
 *  - the last finished run had the same package lists and didn't install them: fail
 *  - they came with lists refreshed after the last run, which ended well: warn,
 *    the next run installs them
 */
class PendingUpdates extends Check
{
    public function name(): string
    {
        return 'updates';
    }

    public function category(): string
    {
        return 'patches';
    }

    public function advice(Server $server): ?string
    {
        return "See why: composer server run --server={$server->name} -- 'apt-get -s dist-upgrade | tail -20'";
    }

    public function slow(): bool
    {
        return true;
    }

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
        SH."\n".UnattendedLog::command();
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
            return $this->security($server, $output, "{$security} security updates pending ({$total} total){$stale}", $details);
        }
        if ($total > $maxTotal) {
            return Result::warn("{$total} updates pending{$stale}")->withHint(self::install($server));
        }
        if ($stale !== '') {
            return Result::warn("package lists not refreshed{$stale}")->withHint(self::install($server));
        }

        return Result::ok($total === 0 ? 'up to date' : "{$total} pending, none security");
    }

    private static function install(Server $server): string
    {
        return "Install them now: composer server run {$server->name} -- 'sudo apt-get update && sudo apt-get -y dist-upgrade'";
    }

    /** Pending security updates: a failure, unless they're new since an automatic run that ended well. */
    private function security(Server $server, Output $output, string $pending, array $details): Result
    {
        $install = self::install($server);
        if ($output->needsSudo()) {
            return Result::fail($pending, $details)->withHint($install);
        }

        $p = $output->pairs();
        $now = (int) ($p['now'] ?? time());
        $lists = (int) ($p['lists'] ?? 0);
        $log = UnattendedLog::fromOutput($output);
        $run = $log->lastFinished();
        $see = UnattendedUpgrades::seeLog($server);

        if ($run === null) {
            return $log->runs === []
                ? Result::warn("{$pending}: no automatic run yet", $details)->withHint($install)
                : Result::fail("{$pending}: no automatic run has finished", $details)->withHint("{$see}\n{$install}");
        }
        $ago = self::ago($now - $run['start']);
        if (in_array($run['result'], ['kept', 'error'], true)) {
            return Result::fail("{$pending}: the automatic run {$ago} ".UnattendedLog::describe($run), [...$details, ...$run['errors']])
                ->withHint("{$see}\n{$install}");
        }
        if ($now - $run['start'] > 30 * 3600) {
            return Result::fail("{$pending}: no automatic run has finished since {$ago}", $details)->withHint("{$see}\n{$install}");
        }
        if ($lists <= $run['start']) {
            return Result::fail("{$pending}: the automatic run {$ago} had them and didn't install them", $details)->withHint("{$see}\n{$install}");
        }

        // Nothing is wrong: the next automatic run installs them, so there is nothing to do and no command to offer.
        return Result::ok("{$pending}, new since the automatic run {$ago}: the next run installs them", $details);
    }
}
