<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Backups;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Offsite;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * A backup was restored (`composer server backups --test-restore`) within the last 30 days
 * (SERVER_KIT_RESTORE_TEST_DAYS in .env; 0 turns this off), and that restore worked.
 */
class RestoreTest extends Check
{
    public function name(): string { return 'restore-test'; }

    public function category(): string { return 'backup'; }

    public function applies(Server $server): bool
    {
        return $server->app === 'laravel' && Offsite::restoreDays($server) > 0;
    }

    public function advice(Server $server): ?string
    {
        return "composer server backups --server={$server->name} --test-restore  (restores the newest backup into a throwaway place and checks it)";
    }

    public function command(Server $server): ?string
    {
        $stamp = self::arg(Offsite::stamp($server));

        return <<<SH
        echo "now=\$(date +%s)"
        asroot cat {$stamp} 2>/dev/null || echo "never=1"
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (Backups::settings($server) === null) {
            return Result::skip('set up backups first');
        }
        $p = $output->pairs();
        $days = Offsite::restoreDays($server);

        if (isset($p['never']) || ! isset($p['ts'])) {
            return Result::warn("a restore has never been tested: a backup you haven't restored is a hope")->withHint($this->advice($server));
        }
        $where = ($p['where'] ?? '') === 'offsite' ? 'from the offsite copy' : 'from the copy on the server';
        $age = (int) ($p['now'] ?? time()) - (int) $p['ts'];

        if (($p['result'] ?? '') !== 'ok') {
            return Result::fail('the last restore test failed: '.($p['detail'] ?? 'no reason given'))
                ->withHint("composer server backups --server={$server->name} --test-restore  (runs it again, after you have put right what it says)");
        }
        if ($age > $days * 86400) {
            return Result::warn('the last restore test was '.self::ago($age)." (every {$days} days)")->withHint($this->advice($server));
        }

        return Result::ok(self::ago($age)." {$where}: ".($p['detail'] ?? 'restored'));
    }
}
