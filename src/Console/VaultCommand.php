<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Setup\Vault;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Ask a backup vault (a server of type sftp-backup) what it holds, let a source in, lock one out, or restore the
 * newest backup of a source to check it. Only your computer can: the vault's admin SSH port is closed to everyone else.
 *
 *   composer server vault --server=vault
 *   composer server vault --server=vault --add=website --key=~/.ssh/website_backup.pub
 */
class VaultCommand extends Command
{
    use FirstServer;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:vault
        {server-name? : Shortcut for --server}
        {--server= : The vault (a server of type sftp-backup)}
        {--add= : Let this source in (its alias in .env, or a name: lowercase letters and digits)}
        {--key= : Its public key file (.pub): the one made on the source for these backups}
        {--from= : The address it pushes from (default: its host in .env)}
        {--remove= : Lock this source out; its backups stay}
        {--restore= : Restore the newest backup of this source now, to check it (all, or a source)}';

    protected $description = 'What a backup vault holds; let a source in or lock it out; restore its newest backup to check it';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null) {
            return self::FAILURE;
        }
        if ($server->app !== 'vault') {
            $this->components->error("{$server->name} is a {$server->type} server, not a backup vault. Make one: SERVER_KIT_n_TYPE=sftp-backup in .env, then composer server setup.");

            return self::FAILURE;
        }

        if (($source = (string) $this->option('add')) !== '') {
            return $this->add($servers, $ssh, $server, $source);
        }
        if (($source = (string) $this->option('remove')) !== '') {
            return $this->remote($ssh, $server, Vault::removeClient($source)) === null ? self::FAILURE : self::SUCCESS;
        }
        if ($this->option('restore') !== null) {
            $only = (string) $this->option('restore');
            $out = $this->remote($ssh, $server, Vault::restore($only === '' || $only === 'all' ? null : $only), timeout: 3600);
            if ($out !== null) {
                $this->line(trim($out) ?: '  Nothing to restore yet: no source has sent a backup.');
            }

            return $out === null ? self::FAILURE : self::SUCCESS;
        }

        return $this->show($ssh, $server);
    }

    private function show(Ssh $ssh, \PaulBonnette\ServerKit\Servers\Server $server): int
    {
        $out = $this->remote($ssh, $server, Vault::status(), quiet: true);
        $status = $out === null ? null : json_decode(trim($out), true);
        if (! is_array($status)) {
            $this->components->error("Couldn't read {$server->name}'s ledger. Is it set up? composer server setup {$server->name}");

            return self::FAILURE;
        }
        $this->line("<options=bold>{$server->name}</> · limit {$status['max_age_hours']}h between backups");
        if ($status['sources'] === []) {
            $this->line("  No source is let in yet: composer server vault --server={$server->name} --add=NAME --key=FILE.pub");

            return self::SUCCESS;
        }
        $rows = [];
        foreach ($status['sources'] as $name => $s) {
            $rows[] = [
                $name.($s['enabled'] ? '' : ' (locked out)'),
                $s['newest'] ? $s['newest']['at'] : 'never',
                $s['files'].' ('.round($s['bytes'] / 1048576, 1).' MB)',
                "{$s['kept']['daily']}d {$s['kept']['weekly']}w {$s['kept']['monthly']}m {$s['kept']['yearly']}y",
                $s['restore'] ? $s['restore']['result'].' '.$s['restore']['at'] : 'not yet',
            ];
        }
        $this->table(['Source', 'Newest backup', 'Kept', 'Tiers', 'Last restore check'], $rows);

        return self::SUCCESS;
    }

    private function add(ServerRepository $servers, Ssh $ssh, \PaulBonnette\ServerKit\Servers\Server $vault, string $source): int
    {
        $pushing = $servers->all()[$source] ?? null;   // null: a source that isn't in this .env
        if ($pushing !== null && ($platform = \PaulBonnette\ServerKit\Setup\Platform::declared($vault)) !== null && $platform === \PaulBonnette\ServerKit\Setup\Platform::declared($pushing)) {
            $this->components->error("{$source} and the vault {$vault->name} are both on {$platform}: one outage or one lost account would take the backups with the server. Put the vault on another hosting platform, then try again. (If a PROVIDER line in .env is wrong, correct it.)");

            return self::FAILURE;
        }
        if (($file = (string) $this->option('key')) === '') {
            $this->components->error('Which key? The one made on the source for these backups: --key=FILE.pub');

            return self::FAILURE;
        }
        try {
            $key = Access::readPublicKey($file);
        } catch (\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $address = (string) $this->option('from');
        if ($address === '') {
            if ($pushing === null) {
                $this->components->error("{$source} isn't a server in this .env, so the address it pushes from isn't known. Add it: composer server vault --server={$vault->name} --add={$source} --key={$file} --from=ADDRESS  (when it is in .env under another name, use that: ".implode(', ', array_keys($servers->all())).')');

                return self::FAILURE;
            }
            $found = \PaulBonnette\ServerKit\Firewall\FirewallPolicy::validAddress($pushing->host) ? [$pushing->host] : (\PaulBonnette\ServerKit\Servers\Dns::resolve($pushing->host) ?? []);
            $address = $found[0] ?? '';
        }
        $out = $this->remote($ssh, $vault, Vault::addClient($source, $key, $address !== '' ? $address : null));
        if ($out === null) {
            return self::FAILURE;
        }
        $this->line("  The sources the firewall lets in come from BACKUP_TO in .env: SERVER_KIT_n_BACKUP_TO={$vault->name} on {$source}, then composer server setup {$vault->name} --only=firewall");

        return self::SUCCESS;
    }
}
