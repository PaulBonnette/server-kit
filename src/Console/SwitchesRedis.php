<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Deploy\SiteCheck;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\BasicAuth;
use PaulBonnette\ServerKit\Setup\Redis;
use PaulBonnette\ServerKit\Ssh\Ssh;

/** Point the app at Valkey (or back at its database), look at the site, and undo it when the site stops answering. */
trait SwitchesRedis
{
    /**
     * @param  list<string>  $uses  what it should handle; none: what the app used before
     * @return string|null switched, already or not-deployed; null when it failed (said why)
     */
    private function switchRedis(Ssh $ssh, Server $server, array $uses): ?string
    {
        $before = $this->siteCodeNow($server);
        $out = $this->remote($ssh, $server, Redis::switch($server, $uses), timeout: 400);
        if ($out === null) {
            return null;
        }
        $state = self::pairs($out)['state'] ?? null;
        if ($state !== 'switched') {
            return $state;
        }
        // Only what this broke is undone: a site that failed before is another matter.
        $code = $this->siteCodeNow($server);
        if ($code !== null && $code >= 500 && ($before === null || $before < 500)) {
            $this->line("  <fg=red>✗</> {$server->url} answers {$code} now: going back");
            $this->remote($ssh, $server, Redis::undo($server), timeout: 200);

            return null;
        }
        $this->remote($ssh, $server, Redis::done($server), quiet: true);

        return $state;
    }

    /** What the site answers, or null: no domain, or no answer from here. */
    private function siteCodeNow(Server $server): ?int
    {
        if ($server->url === null) {
            return null;
        }
        $code = null;
        for ($try = 0; $try < 5; $try++) {
            try {
                $code = BasicAuth::apply(Http::timeout(15), $server)->withoutRedirecting()->get($server->url)->status();
            } catch (\Throwable) {
                return null;
            }
            if (! SiteCheck::worthAnotherTry($code)) {
                break;
            }
            $try < 4 && sleep(2);   // PHP-FPM was just reloaded
        }

        return $code;
    }
}
