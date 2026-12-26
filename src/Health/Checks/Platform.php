<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Platform as Where;

/**
 * A backup vault is on another hosting platform than the servers that push to it: if one platform has an outage,
 * or closes or loses an account, the backups are not lost with the servers. The platform is read from the server's
 * firmware, or said in .env (SERVER_KIT_n_PROVIDER); the vault's own is the one .env says.
 */
class Platform extends Check
{
    public function name(): string
    {
        return 'platform';
    }

    public function category(): string
    {
        return 'backup';
    }

    public function applies(Server $server): bool
    {
        return $server->app === 'vault' || (string) $server->setting('backup_to', '') !== '';
    }

    public function advice(Server $server): ?string
    {
        return 'Add: SERVER_KIT_n_PROVIDER=NAME to the lines of '.$server->name.' in .env (the hosting platform: digitalocean, hetzner, aws...).';
    }

    public function command(Server $server): ?string
    {
        return Where::COMMAND;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $found = $output->pairs();
        $detected = Where::detect($found);
        $declared = Where::declared($server);
        $own = $declared ?? $detected;

        if ($declared !== null && $detected !== null && $declared !== $detected) {
            return Result::warn("SERVER_KIT_n_PROVIDER says {$declared}, but this server is on {$detected}")
                ->withHint("Check: change the PROVIDER line in .env to {$detected}, or fix the server's address if it moved.");
        }
        if ($own === null) {
            $what = trim(($found['vendor'] ?? '').' '.($found['product'] ?? '')) ?: 'nothing it names';

            return Result::warn("can't tell which hosting platform this is (the server says: {$what})")
                ->withHint('Add: SERVER_KIT_n_PROVIDER=NAME to the lines of '.$server->name.' in .env (digitalocean, hetzner, aws... whatever you call it), so that backups can be kept on another one.');
        }

        // The other end is what .env says: the check can't ask another server.
        $others = $server->app === 'vault'
            ? (array) $server->setting('vault.source_providers', [])
            : [(string) $server->setting('backup_vault.name') => $server->setting('backup_vault.provider')];
        $same = [];
        $unknown = [];
        foreach ($others as $name => $provider) {
            if ($provider === null || $provider === '') {
                $unknown[] = (string) $name;
            } elseif ($provider === $own) {
                $same[] = (string) $name;
            }
        }

        if ($same !== []) {
            $who = $server->app === 'vault' ? implode(', ', $same).' push here' : "its vault {$same[0]}";

            return Result::fail("on {$own}, the same platform as {$who}: one outage or one lost account takes the backups with the servers")
                ->withHint('Check: move the vault to another hosting platform (another provider, not only another account) and set it up there. If the PROVIDER line in .env is wrong, correct it.');
        }
        if ($unknown !== []) {
            return Result::warn("on {$own}; can't compare with ".implode(', ', $unknown).': its platform is not in .env')
                ->withHint('Add: SERVER_KIT_n_PROVIDER=NAME to the lines of '.implode(' and ', $unknown).' in .env.');
        }

        return Result::ok("on {$own}, not the platform of ".implode(', ', array_map('strval', array_keys($others))));
    }
}
