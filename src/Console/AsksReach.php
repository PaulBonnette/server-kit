<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\Reach;

/**
 * "How does https work for this domain?" for a domain that points at a private address: Let's Encrypt can't reach
 * it over port 443, so the certificate has to come through DNS. The answer is kept in .env (SERVER_KIT_n_DNS:
 * cloudflare, manual or none) and never asked again. Used by deploy and by setup; needs pick(), reload().
 */
trait AsksReach
{
    /** Null: stop (the .env couldn't be written). */
    protected function askReach(Server $server): ?Server
    {
        if (Reach::decided($server) || $server->app !== 'laravel' || $server->url === null || Provision::isPlain($server)
            || Provision::webServer($server) !== 'caddy' || $this->option('yes') || ! $this->input->isInteractive()) {
            return $server;
        }
        $host = Provision::siteHost($server);
        if (! Dns::onlyPrivate(Dns::resolve($host) ?? [])) {
            return $server;
        }
        $answer = $this->pick("How will {$host} (on a private network) obtain its https certificate?", [
            'none' => "Skip (I'll take care of it)",
            'cloudflare' => "Cloudflare DNS (a token, then it renews itself)",
            'manual' => 'Manual DNS (you add a TXT record every ~60 days)',
        ], 'cloudflare');

        $values = ['DNS' => $answer];
        if ($answer === 'cloudflare') {
            foreach (Reach::cloudflareSteps($host, $server->host) as $line) {
                $this->line($line);
            }
            $token = '';
            for ($try = 0; $try < 3; $try++) {
                $token = trim((string) $this->secret('Cloudflare API token (hidden)'));
                if ($token === '' || Reach::tokenLooksRight($token)) {
                    break;
                }
                $this->line("  <fg=red>✗</> That doesn't look like an API token (letters, digits, - and _ only, no spaces or quotes). Copy it again from Cloudflare.");
                $token = '';
            }
            if ($token === '') {
                $this->line("  Left undecided: ask again next time, or set it now: composer server edit {$server->name} --dns=cloudflare --dns-token=…");

                return $server;
            }
            $values['DNS_TOKEN'] = $token;
        }

        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        foreach ($values as $key => $value) {
            $content = $content === null ? null : EnvFile::setServerValue($content, $server->name, $key, $value);
        }
        if ($content === null || @file_put_contents($env, $content) === false) {
            $this->components->error("Couldn't write .env. Run: composer server edit {$server->name} --dns={$answer}".($answer === 'cloudflare' ? ' --dns-token=…' : ''));

            return null;
        }
        $n = EnvFile::serverIndex($content, $server->name);
        foreach (array_keys($values) as $key) {
            $this->line("  <fg=green>✓</> .env: added SERVER_KIT_{$n}_{$key}".($key === 'DNS_TOKEN' ? ' (the value is not shown)' : "={$answer}"));
        }
        if ($answer === 'manual') {
            $this->line("  When deploy ends, get the certificate: composer server certificate {$server->name}");
        }

        return $this->reload($server);
    }
}
