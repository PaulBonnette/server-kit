<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Setup\Database;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\Software;
use Symfony\Component\Process\Process;

/**
 * Change a server's settings in .env (SERVER_KIT_n_*). In a terminal with no
 * options it asks for each one, the current value as the default; with options
 * it changes only those. A new address, or --forget-key after rebuilding a
 * server, removes the old saved host key so SSH connects to the new one.
 */
class EditCommand extends Command
{
    use FirstServer;
    use Targets;

    protected $signature = 'server:edit
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--alias= : New alias (lowercase letters and digits), as composer server rename does}
        {--host= : IP address or domain}
        {--user= : Log in as}
        {--port= : SSH port}
        {--url= : The site\'s domain, e.g. example.com ("-" to clear)}
        {--type= : Its type (laravel-caddy, laravel-nginx, pi-python, pi-python-http, sftp-backup)}
        {--tags= : Comma-separated tags ("-" to clear)}
        {--branch= : The branch deploy puts on it}
        {--identity= : SSH key file to log in with ("-" to clear)}
        {--database= : Its database: postgresql, mysql, mariadb or sqlite ("-" for its type\'s)}
        {--db-password= : The app\'s database password ("-" to clear; with no options, asked without echo)}
        {--software= : Software recipes to install (comma separated, "-" for none): see software in config/server-kit.php}
        {--apt-install= : Extra apt packages to install (comma separated, "-" for none)}
        {--dns= : Get its certificate through DNS, so no inbound port is needed: cloudflare, manual (you add a TXT record), none (skip: you take care of it); "-" for Let\'s Encrypt over port 443}
        {--dns-token= : The DNS provider\'s API token ("-" to clear; never shown)}
        {--basic-auth= : A user name and password in front of the whole site, as user:password ("-" to clear; never shown)}
        {--forget-key : Forget the saved SSH host key (after rebuilding the server)}';

    protected $description = 'Change a server\'s settings in .env (address, user, domain, ...)';

    /** option => [.env key, question] */
    private const FIELDS = [
        'alias' => ['ALIAS', 'Alias'],
        'host' => ['HOST', 'IP address or domain'],
        'user' => ['USER', 'Log in as (a rebuilt cloud server: root)'],
        'port' => ['PORT', 'SSH port'],
        'url' => ['URL', 'Site\'s domain ("-" for none)'],
        'type' => ['TYPE', 'Type'],
        'tags' => ['TAGS', 'Tags, comma separated ("-" for none)'],
        'branch' => ['BRANCH', 'Branch deploy puts on it'],
        'identity' => ['IDENTITY', 'SSH key file ("-" for your usual keys)'],
        'database' => ['DATABASE', 'Database: postgresql, mysql, mariadb or sqlite ("-" for its type\'s)'],
        'db-password' => ['DB_PASSWORD', 'Database password'],
        'software' => ['SOFTWARE', 'Software recipes, comma separated ("-" for none)'],
        'apt-install' => ['APT_INSTALL', 'Extra apt packages, comma separated ("-" for none)'],
        'dns' => ['DNS', 'How its certificate comes behind a firewall: cloudflare, manual, or none (skip: you take care of it); "-" for Let\'s Encrypt over port 443'],
        'dns-token' => ['DNS_TOKEN', 'DNS provider API token'],
        'basic-auth' => ['BASIC_AUTH', 'A user name and password in front of the whole site, as user:password ("-" for none)'],
    ];

    /** Values that are never shown. */
    private const SECRET = ['db-password', 'dns-token', 'basic-auth'];

    /** Asked in a terminal when no option is given (the rest stay option-only). */
    private const ASKED = ['host', 'user', 'port', 'url', 'db-password', 'type', 'tags', 'branch'];

    public function handle(ServerRepository $servers): int
    {
        Warning::show($this);

        $servers->withoutUserCheck();   // this is where a missing user is put right
        $server = $this->oneServer($servers, 'server-name');
        if ($server === null) {
            return self::FAILURE;
        }

        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        if (EnvFile::serverIndex($content, $server->name) === null) {
            $this->components->error("{$server->name} isn't in .env (no SERVER_KIT_n_ALIAS={$server->name} line): edit it where it's defined, e.g. config/server-kit.php.");

            return self::FAILURE;
        }

        $current = self::current($server);
        $given = array_filter(array_intersect_key($this->options(), self::FIELDS), fn ($v) => $v !== null);
        $forget = (bool) $this->option('forget-key');

        if ($given === [] && ! $forget) {
            if (! $this->input->isInteractive()) {
                $this->components->error('Without a terminal, say what to change, e.g. composer server edit '.$server->name.' --host=203.0.113.10 --user=root');

                return self::FAILURE;
            }
            $this->line("Editing <options=bold>{$server->name}</>. Press Enter to keep a value, or type - to clear the domain, tags or password.");
            foreach (self::ASKED as $field) {
                $given[$field] = $this->askFor($field, $current[$field], $server);
            }
        }

        // A rebuilt cloud server has only root again (a Pi keeps the login you gave it when you wrote its card).
        $mayNeedRoot = $forget && ! isset($given['user']) && $server->app === 'laravel' && ! in_array($server->user, ['root', null], true);
        if ($mayNeedRoot && $this->input->isInteractive()
            && $this->confirm("A rebuilt cloud server usually has only root. Log in as root instead of {$server->user}? (setup makes {$server->user} again)", true)) {
            $given['user'] = 'root';
            $mayNeedRoot = false;
        }

        // Check and tidy what was given; stop at the first bad value when not asking.
        $new = [];
        foreach ($given as $field => $value) {
            $value = self::normalize($field, trim((string) $value));
            if (($problem = self::problem($field, $value, $server)) !== null) {
                $this->components->error($problem);

                return self::FAILURE;
            }
            if ($value !== $current[$field]) {
                $new[$field] = $value;
            }
        }

        if ($new === [] && ! $forget) {
            $this->line('Nothing changed.');

            return self::SUCCESS;
        }

        // Who logs in belongs to the machine: its other sites must change along, or their entries would disagree
        // and every command would stop. So "no" changes nothing. Without a terminal they change, and it says so.
        if (isset($new['user']) && ! isset($new['host']) && ! isset($new['port'])) {
            $others = array_map(fn (Server $s) => $s->name, array_filter(
                $servers->onSameMachine($server),
                fn (Server $s) => $s->name !== $server->name && $s->user !== $new['user'],
            ));
            if ($others !== [] && $this->input->isInteractive()) {
                $this->line("{$server->name} shares its server with ".self::names($others).'.');
                if (! $this->confirm('Log in as '.$new['user'].' for '.(count($others) === 1 ? 'that site' : 'those sites').' too?', true)) {
                    $this->line('Nothing changed: sites on one server must log in as the same user.');

                    return self::SUCCESS;
                }
            }
        }

        // A name is also on the server: rename does both, and leaves .env alone when the server says no.
        if (isset($new['alias'])) {
            if ($this->call('server:rename', array_filter(['--old' => $server->name, '--new' => $new['alias'], '--yes' => ! $this->input->isInteractive()])) !== self::SUCCESS) {
                return self::FAILURE;
            }
            $server = $this->laravel->make(ServerRepository::class)->withoutUserCheck()->find($new['alias']);   // as .env has it now
            $content = (string) file_get_contents($env);
            unset($new['alias']);
            if ($new === [] && ! $forget) {
                return self::SUCCESS;
            }
        }

        $name = $server->name;
        foreach ($new as $field => $value) {
            $saved = $field === 'url' && $value !== '' ? "https://{$value}" : $value;   // as deploy saves it
            $content = EnvFile::setServerValue($content, $name, self::FIELDS[$field][0], $saved) ?? $content;
        }
        // The sites that change along, as asked above. With a new address too, only this entry moves.
        $together = isset($new['user']) && ! isset($new['host']) && ! isset($new['port'])
            ? $this->laravel->make(ServerRepository::class)->withoutUserCheck()->onSameMachine($server)
            : [];
        $files = EnvFile::withUser($this->laravel, $together, $new['user'] ?? '', [$env => $content]);
        foreach ($new === [] ? [] : array_keys($files) as $file) {
            if (! is_writable($file)) {
                $this->components->error("Couldn't write {$file}, so nothing was changed. Check that it is writable: ls -l {$file}");

                return self::FAILURE;
            }
        }
        foreach ($new === [] ? [] : $files as $file => $text) {
            file_put_contents($file, $text);
        }
        foreach ([$server, ...$together] as $each) {
            self::loadServersFrom($files[EnvFile::pathFor($this->laravel, $each)], (string) $each->setting('home', ''));
        }

        foreach ($new as $field => $value) {
            if (in_array($field, self::SECRET, true)) {   // never shown
                $this->components->task('.env: db-password '.($value === '' ? 'cleared' : 'changed'), fn () => true);

                continue;
            }
            if ($field === 'user' && count($together) > 1) {
                $this->line('  <fg=green>✓</> .env: '.self::names(array_map(fn (Server $s) => $s->name, $together))." log in as {$value} (one server)");

                continue;
            }
            $was = $current[$field] === '' ? '(none)' : $current[$field];
            $this->components->task(".env: {$field} {$was} → ".($value === '' ? '(none)' : $value), fn () => true);
        }
        if (isset($new['type']) && str_starts_with((string) $new['type'], 'laravel-') && $server->type !== $new['type'] && str_starts_with($server->type, 'laravel-')) {
            $this->line("  The web server changes with the type: composer server setup {$name}  (asks first, tests the new config while the old web server keeps serving, then swaps them; the old one's settings stay on the server)");
        }
        if (isset($new['apt-install'])) {
            $this->line("  Setup installs it: composer server setup {$name}. (Packages taken out of this list stay installed.)");
        }
        if (isset($new['basic-auth'])) {
            $this->line("  Setup puts it on the server: composer server setup {$name}");
        }
        if (isset($new['software'])) {
            $this->line("  Setup installs it: composer server setup {$name}. (Software taken out of this list stays installed.)");
        }
        if (isset($new['dns']) || isset($new['dns-token'])) {
            $this->line("  Deploy to put it on the server: composer server deploy {$name}");
        }
        if (isset($new['db-password'])) {
            $this->line("<fg=yellow>!</> The database name ({$name}), user ({$name}_user) and password are used only when deploy makes the app's .env. If {$name} already has one, it keeps the old ones.");
        }

        // A new address, or the same address on a rebuilt server: the saved host key is stale.
        if (isset($new['host']) || isset($new['port']) || $forget || $this->askRebuilt($given, $server)) {
            $this->forgetHostKey($server->host, $server->port);
        }

        if ($mayNeedRoot) {
            $this->line("  Still logging in as {$server->user}. If the rebuilt server has only root: composer server edit {$name} --user=root");
        }

        return self::SUCCESS;
    }

    /** @param  array<string>  $names  "blog", "blog and shop", "web, blog and shop" */
    private static function names(array $names): string
    {
        $last = (string) array_pop($names);

        return $names === [] ? $last : implode(', ', $names)." and {$last}";
    }

    /** @return array<string, string> the server's settings as they appear in .env ('' = none) */
    private static function current(Server $server): array
    {
        return [
            'alias' => $server->name,
            'host' => $server->host,
            'user' => (string) $server->user,
            'port' => (string) $server->port,
            'url' => $server->url !== null ? (string) preg_replace('#^https://#', '', $server->url) : '',
            'type' => $server->type,
            'tags' => implode(',', $server->tags),
            'branch' => $server->branch,
            'identity' => (string) $server->identity,
            'db-password' => (string) $server->setting('app.database_password'),
            'software' => implode(',', (array) $server->setting('software_use', [])),
            'dns' => (string) $server->setting('app.dns'),
            'dns-token' => (string) $server->setting('app.dns_token'),
            'basic-auth' => (string) $server->setting('app.basic_auth'),
            'apt-install' => implode(',', (array) $server->setting('apt_install', [])),
        ];
    }

    private function askFor(string $field, string $current, Server $server): string
    {
        if ($field === 'db-password' && $current === '') {
            $this->line("Database password will be initialized on the server with a random string. (To choose one: composer server edit {$server->name} --db-password=...)");

            return '';
        }
        while (true) {
            $shown = $current;
            $value = $field === 'db-password'   // not echoed or shown; Enter keeps it
                ? (trim((string) $this->secret('Database password (Enter to keep, - to clear)')) ?: $current)
                : trim((string) $this->ask($field === 'type' ? 'Type ('.implode(', ', array_keys((array) config('server-kit.types', []))).')' : self::FIELDS[$field][1], $shown === '' ? null : $shown));
            $problem = self::problem($field, self::normalize($field, $value), $server);
            if ($problem === null) {
                return $value;
            }
            $this->line("  <fg=yellow>!</> {$problem}");
        }
    }

    private static function normalize(string $field, string $value): string
    {
        if ($value === '-' && in_array($field, ['url', 'tags', 'identity', 'db-password', 'database', 'dns', 'dns-token', 'software', 'apt-install', 'basic-auth'], true)) {
            return '';
        }

        return match ($field) {
            'alias', 'type', 'host', 'database', 'dns' => strtolower($value),
            'software' => implode(',', Software::names($value)),
            'apt-install' => implode(',', array_filter(preg_split('/[\s,]+/', strtolower($value)) ?: [])),
            'url' => $value === '' ? '' : strtolower((string) preg_replace('#^https?://#i', '', rtrim($value, '/'))),
            'tags' => implode(',', array_filter(array_map('trim', explode(',', strtolower($value))))),
            default => $value,
        };
    }

    /** Why $value can't be used for $field, or null. */
    private static function problem(string $field, string $value, Server $server): ?string
    {
        $known = (array) config('server-kit.servers', []);

        return match ($field) {
            'alias' => Server::aliasProblem($value) ?? ($value !== $server->name && isset($known[$value]) ? "{$value} is taken." : null),
            'host' => self::validHost($value) ? null : "{$value} isn't an IP address or domain.",
            'user' => preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $value) ? null : "{$value} isn't a user name.",
            'port' => ctype_digit($value) && (int) $value >= 1 && (int) $value <= 65535 ? null : "{$value} isn't a port (1-65535).",
            'url' => $value === '' || preg_match('/^[a-z0-9.-]+\.[a-z]{2,}(:\d+)?$/i', $value) ? null : "{$value} isn't a domain, e.g. example.com.",
            'type' => self::typeProblem($value),
            'tags' => preg_match('/^([a-z0-9-]+(,[a-z0-9-]+)*)?$/', $value) ? null : 'Tags: letters, digits and -, separated by commas.',
            'branch' => preg_match('#^(?!-)(?!.*\.\.)[A-Za-z0-9._/-]+(?<![./])$#', $value) ? null : "{$value} isn't a valid branch name.",
            'db-password' => $value === '' ? null : self::passwordProblem($value),
            'database' => $value === '' || in_array($value, [...array_keys(Database::SERVICES), 'sqlite'], true)
                ? null : "{$value} isn't a database: postgresql, mysql, mariadb or sqlite.",
            'software' => ($unknown = array_diff(Software::names($value), array_keys((array) config('server-kit.software', [])))) === []
                ? null : 'No software recipe called '.implode(', ', $unknown).'. The recipes are: '.implode(', ', array_keys((array) config('server-kit.software', []))).'.',
            'apt-install' => array_reduce(array_filter(preg_split('/[\s,]+/', $value) ?: []), fn ($found, $p) => $found ?? (preg_match('/^[A-Za-z0-9][A-Za-z0-9+.-]*$/', $p) ? null : "{$p} isn't an apt package name (like ffmpeg or python3-smbus)."), null),
            'basic-auth' => $value === '' || (str_contains($value, ':') && preg_match('/^[A-Za-z0-9._-]{1,32}$/', explode(':', $value, 2)[0]) && strlen(explode(':', $value, 2)[1]) >= 8) ? null : 'Use user:password, with a user name of letters, digits, dots and dashes, and a password of at least 8 characters.',
            'dns' => $value === '' || in_array($value, ['manual', 'none'], true) || isset(Provision::DNS_PROVIDERS[$value]) ? null : "{$value} isn't a DNS provider server-kit can use: ".implode(', ', array_keys(Provision::DNS_PROVIDERS)).'.',
            'dns-token' => $value === '' || preg_match('/^[A-Za-z0-9_-]{20,100}$/', $value) ? null : "That doesn't look like an API token (letters, digits, - and _ only, no spaces or quotes). Copy it again from the DNS provider.",
            'identity' => $value === '' || ! preg_match('/[\x00-\x1f]/', $value) ? null : 'That isn\'t a file path.',
            default => null,
        };
    }

    /** Why $type isn't a type in the config, or null. */
    public static function typeProblem(string $type): ?string
    {
        $types = array_keys((array) config('server-kit.types', []));

        return in_array($type, $types, true) ? null : "{$type} isn't a type in config/server-kit.php (".implode(', ', $types).').';
    }

    /** Why $password can't be the database password, or null. Kept to characters that are safe in .env and SQL. */
    public static function passwordProblem(string $password): ?string
    {
        if (strlen($password) < 12) {
            return 'Use at least 12 characters.';
        }

        return preg_match('/^[A-Za-z0-9._~@%^+=,:!*-]+$/', $password) ? null : 'Use letters, digits and . _ ~ @ % ^ + = , : ! * - (no spaces, quotes, # or $).';
    }

    /** Same address after asking: was the server rebuilt? Then its host key changed. */
    private function askRebuilt(array $given, Server $server): bool
    {
        return array_key_exists('host', $given)
            && $this->input->isInteractive()
            && ! $this->option('forget-key')
            && $this->confirm("Was {$server->name} rebuilt (a fresh install at the same address)? Then forget its old SSH host key", false);
    }

    private function forgetHostKey(string $host, int $port): void
    {
        $entry = $port === 22 ? $host : "[{$host}]:{$port}";
        // Under WSL, Windows' own ssh keeps a second list, which setup can use to add your key.
        if (Access::onWsl()) {
            $windows = new Process(['sh', '-c', 'command -v ssh-keygen.exe >/dev/null && ssh-keygen.exe -R "$1"', 'sh', $entry]);
            $windows->run();
            if (str_contains($windows->getOutput(), 'updated')) {
                $this->components->task("Windows known_hosts: old host key for {$entry} removed", fn () => true);
            }
        }
        $known = (getenv('HOME') ?: ($_SERVER['HOME'] ?? '')).'/.ssh/known_hosts';
        if (! is_file($known)) {
            return;
        }
        $remove = new Process(['ssh-keygen', '-R', $entry, '-f', $known]);
        $remove->run();
        $this->components->task(
            "~/.ssh/known_hosts: old host key for {$entry} ".(str_contains($remove->getOutput(), 'updated') ? 'removed' : 'not there'),
            fn () => true,
        );
    }
}
