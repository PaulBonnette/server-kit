<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * Something keeps the sitemap up to date: spatie/laravel-sitemap is installed, a job in Laravel's schedule makes the
 * sitemap every night (composer server sitemap adds both), and the file is under a week old, so that job really runs.
 * What is in the sitemap is the check `sitemap`. A site that makes its own says so: composer server excuse.
 */
class SitemapJob extends Check
{
    public function name(): string
    {
        return 'sitemap-job';
    }

    public function category(): string
    {
        return 'web';
    }

    /** Not for a site behind a password (a staging copy): search engines can't see it, nor can the package. */
    public function applies(Server $server): bool
    {
        return $server->app === 'laravel' && $server->path !== null && $server->url !== null
            && (string) $server->setting('app.basic_auth', '') === '';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server sitemap {$server->name}  (adds the nightly job, or makes the sitemap now)";
    }

    public function command(Server $server): ?string
    {
        $path = escapeshellarg((string) $server->path);
        $user = escapeshellarg(Provision::appUser($server));

        return <<<SH
        d={$path}; if asroot test -d "\$d/current"; then d="\$d/current"; fi
        if asroot test -f "\$d/artisan"; then
          echo "sitemap_package=\$(asroot test -d "\$d/vendor/spatie/laravel-sitemap" && echo yes || echo no)"
          echo "sitemap_made=\$(asroot stat -c %Y "\$d/public/sitemap.xml" 2>/dev/null)"
          echo "sitemap_now=\$(date +%s)"
          # As the app's own user, so nothing in its folder becomes root's. No answer: not known.
          jobs=\$(asroot sudo -n -u {$user} sh -c 'cd "\$1" && php artisan schedule:list --no-ansi' _ "\$d" 2>/dev/null) && [ -n "\$jobs" ] \
            && echo "sitemap_job=\$(printf '%s' "\$jobs" | grep -qi sitemap && echo yes || echo no)"
        fi
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output?->pairs() ?? [];
        if (! isset($p['sitemap_package'])) {
            return Result::skip('no app on the server yet');
        }
        $command = "composer server sitemap {$server->name}";
        if ($p['sitemap_package'] !== 'yes') {
            return Result::warn("spatie/laravel-sitemap isn't installed, so nothing keeps the sitemap up to date")
                ->withHint("Run: {$command}  (adds it and a nightly job, asking first)\nThis site makes its own sitemap? Then say so: composer server excuse --server={$server->name} --check=sitemap-job --until=forever --reason=\"the site makes its own sitemap\"");
        }
        if (($p['sitemap_job'] ?? '') === 'no') {
            return Result::fail('no job makes the sitemap: it is not in the schedule (php artisan schedule:list)')
                ->withHint("Run: {$command}  (adds the nightly job, asking first)\nThen: composer server deploy {$server->name}  (puts it on the server)");
        }
        $made = (int) ($p['sitemap_made'] ?? 0);
        if ($made === 0) {
            return Result::warn('no sitemap made yet: the nightly job makes public/sitemap.xml')
                ->withHint("Run: {$command}  (makes it now)");
        }
        $hours = intdiv(max(0, (int) ($p['sitemap_now'] ?? time()) - $made), 3600);
        $days = intdiv($hours, 24);
        if ($days >= max(1, (int) $server->setting('app.sitemap_days', 7))) {
            return Result::fail("the sitemap is {$days} days old: its nightly job doesn't run, or fails")
                ->withHint("Run: {$command}  (makes it now, or says why it can't)\nWhy: composer server run {$server->name} -- 'cd {$server->path} && php artisan schedule:list'  (sitemap:generate must be in the list)");
        }

        return Result::ok('spatie/laravel-sitemap made the sitemap '.($hours < 48 ? "{$hours}h" : "{$days} days").' ago');
    }
}
