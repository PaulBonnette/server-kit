<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Deploy\ManualCertificate;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * Get (or renew) the certificate of a server whose DNS challenge is done by hand (SERVER_KIT_n_DNS=manual):
 * shows the TXT record to add, waits until it is visible, then lets Let's Encrypt check it.
 */
class CertificateCommand extends Command
{
    use FirstServer;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:certificate
        {server-name? : Shortcut for --server}
        {--server= : Server name}';

    protected $description = "Get or renew the https certificate of a server that uses manual DNS (you add one TXT record)";

    /** @var (callable(string): ?list<string>)|null  replaces the TXT lookup (tests) */
    public static $txt = null;

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'certificate')) {
            return self::FAILURE;
        }
        $host = Provision::siteHost($server);
        if ($server->app !== 'laravel' || $host === '' || (string) $server->setting('app.dns', '') !== 'manual') {
            $this->components->error("{$server->name} doesn't use manual DNS. To use it: composer server edit {$server->name} --dns=manual  (then run this again)");

            return self::FAILURE;
        }

        $this->newLine();
        $this->line("<options=bold>▸ Certificate for {$host}</>");
        if ($this->remote($ssh, $server, ManualCertificate::start($server), timeout: 300) === null) {
            return self::FAILURE;
        }
        $out = (string) $this->remote($ssh, $server, ManualCertificate::waitForRecord(), quiet: true, timeout: 120);
        $pairs = self::pairs($out);
        if (! isset($pairs['record'])) {
            $log = array_map(fn ($l) => substr($l, 4), preg_grep('/^log=/', preg_split('/\R/', $out) ?: []) ?: []);
            $this->line("  <fg=yellow>!</> No TXT record was needed: ".(implode(' | ', $log) ?: 'Let\'s Encrypt had nothing to ask.'));
            $this->line("  If the certificate is still valid that is fine. To check: composer server health {$server->name}");

            return self::SUCCESS;
        }
        [$name, $value] = array_pad(explode('|', $pairs['record'], 2), 2, '');
        $name = '_acme-challenge.'.preg_replace('/^\*\./', '', $name);
        $this->newLine();
        $this->line('  Add this TXT record at your DNS provider:');
        $this->line("    Name:   <options=bold>{$name}</>");
        $this->line("    Value:  <options=bold>{$value}</>");
        if ($this->input->isInteractive()) {
            $this->ask('Press Enter when it is added');
        }

        $seen = false;
        for ($i = 0; $i < 24 && ! $seen; $i++) {
            $seen = in_array($value, self::lookup($name) ?? [], true);
            $seen || sleep(5);
        }
        $this->line($seen ? '  <fg=green>✓</> the record is visible' : "  <fg=yellow>!</> the record isn't visible from here yet (DNS can take a few minutes): asking Let's Encrypt anyway");

        $result = self::pairs((string) $this->remote($ssh, $server, ManualCertificate::finish($server), quiet: true, timeout: 300));
        if (($result['result'] ?? '') !== 'ok') {
            $this->line("  <fg=red>✗</> Let's Encrypt didn't give the certificate (".($result['result'] ?? 'no answer').').');
            $this->line('    Check the TXT record is exactly as shown (no quotes, the whole value), wait a few minutes, then run this again: composer server certificate '.$server->name);

            return self::FAILURE;
        }
        $this->line('  <fg=green>✓</> certificate received'.(isset($result['expires']) ? ", {$result['expires']}" : ''));

        // Caddy's site file says which certificate to serve: write it, and reload.
        if ($this->remote($ssh, $server, Provision::caddy($server), timeout: 300) === null) {
            return self::FAILURE;
        }
        $this->newLine();
        $this->line("  Renew it before it ends (30 days before is fine): composer server certificate {$server->name}");

        return self::SUCCESS;
    }

    /** @return list<string>|null the TXT values of $name */
    public static function lookup(string $name): ?array
    {
        if (self::$txt !== null) {
            return (self::$txt)($name);
        }
        $records = @dns_get_record($name, DNS_TXT);

        return $records === false ? null : array_map(fn ($r) => (string) ($r['txt'] ?? ''), $records);
    }
}
