<?php

namespace PaulBonnette\ServerKit\Servers;

use InvalidArgumentException;
use PaulBonnette\ServerKit\ConfigFile;
use PaulBonnette\ServerKit\ConfigMerge;
use PaulBonnette\ServerKit\Deploy\Source;
use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Project;
use PaulBonnette\ServerKit\Setup\Database;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\Redis;
use PaulBonnette\ServerKit\Setup\Software;

/**
 * Builds Server objects from the server-kit config and picks servers by name or tag.
 */
final class ServerRepository
{
    /** The type of a server without SERVER_KIT_n_TYPE. */
    public const DEFAULT_TYPE = 'laravel-caddy';

    /** @param  array<string, mixed>  $config  the whole server-kit config */
    public function __construct(private readonly array $config) {}

    /** Whether a server with no SERVER_KIT_n_USER is refused (every command that connects) or let through (edit and list, which fix and show it). */
    private bool $requireUser = true;

    /** For the commands that mend or show a server with no user: edit and list. */
    public function withoutUserCheck(): self
    {
        $this->requireUser = false;

        return $this;
    }

    /** Names of the servers that have an alias and a host but no SERVER_KIT_n_USER. @return list<string> */
    public function withoutUser(): array
    {
        return array_map(
            fn ($name) => (string) $name,
            array_keys(array_filter((array) ($this->config['servers'] ?? []), fn ($entry) => trim((string) (((array) $entry)['user'] ?? '')) === '')),
        );
    }

    /**
     * Stops on a mistake in .env, here or in a folder SERVER_KIT_PROJECTS lists. The servers may then be missing, so
     * this comes before anything that would say there are none.
     *
     * @param  array<string, mixed>  $config  config('server-kit')
     *
     * @throws InvalidArgumentException
     */
    public static function readable(array $config): void
    {
        $problem = $config['projects_problem'] ?? $config['env_problem'] ?? null;
        if ($problem !== null) {
            throw new InvalidArgumentException((string) $problem);
        }
    }

    /** @return array<string, Server> keyed by name */
    public function all(): array
    {
        self::readable($this->config);
        $servers = [];
        foreach ($this->config['servers'] ?? [] as $name => $entry) {
            $servers[$name] = $this->make((string) $name, (array) $entry);
        }

        self::sameMachine($servers);

        return self::withBackupSources(self::withSharedPorts(self::withSharedServer(self::withOneHostname($servers))));
    }

    /** @return list<Server> this server's entry and the others for the same machine, in the order of .env; a tunnel (localhost) stands alone */
    public function onSameMachine(Server $server): array
    {
        if (in_array(strtolower($server->host), ['localhost', '127.0.0.1', '::1'], true)) {
            return [$server];
        }

        return array_values(array_filter($this->all(), fn (Server $s) => strtolower($s->host) === strtolower($server->host) && $s->port === $server->port));
    }

    /**
     * Several Laravel apps on one machine: the checks then count only an app's own queue workers and scheduler.
     *
     * @param  array<string, Server>  $servers
     * @return array<string, Server>
     */
    private static function withSharedServer(array $servers): array
    {
        $apps = array_count_values(array_map(fn (Server $s) => strtolower($s->host).':'.$s->port, array_filter($servers, fn (Server $s) => $s->app === 'laravel')));
        foreach ($servers as $name => $server) {
            if ($server->app === 'laravel' && $apps[strtolower($server->host).':'.$server->port] > 1) {
                $servers[$name] = $server->withConfig(['shares_server' => true] + $server->config);
            }
        }

        return $servers;
    }

    /**
     * Several sites on one machine: its hostname is the first one's in .env, so setting up another
     * doesn't rename the server. A hostname set in an entry's own settings stays.
     *
     * @param  array<string, Server>  $servers
     * @return array<string, Server>
     */
    private static function withOneHostname(array $servers): array
    {
        $first = [];
        foreach ($servers as $name => $server) {
            $machine = strtolower($server->host).':'.$server->port;
            if (in_array(strtolower($server->host), ['localhost', '127.0.0.1', '::1'], true)) {
                continue;   // a tunnel can lead anywhere
            }
            if (! isset($first[$machine])) {
                $first[$machine] = $server;
            } elseif ($server->setting('hostname', true) === true) {
                $config = $server->config;
                $set = $first[$machine]->setting('hostname', true);
                $config['hostname'] = $set === true ? $first[$machine]->name : $set;
                $servers[$name] = $server->withConfig($config);
            }
        }

        return $servers;
    }

    /**
     * Entries with the same HOST and SSH port are one machine, so what describes the machine must agree:
     * who logs in, the type, the key file, who may SSH in. Said when .env is loaded, naming the entries,
     * so a changed line in one doesn't quietly leave the other behind. An entry that leaves one out isn't a conflict.
     *
     * @param  array<string, Server>  $servers
     */
    private static function sameMachine(array $servers): void
    {
        $machines = [];
        foreach ($servers as $server) {
            if (in_array(strtolower($server->host), ['localhost', '127.0.0.1', '::1'], true)) {
                continue;   // a tunnel can lead anywhere
            }
            $machines["{$server->host}:{$server->port}"][] = $server;
        }
        foreach ($machines as $machine => $group) {
            if (count($group) < 2) {
                continue;
            }
            $fields = [
                'USER' => fn (Server $s) => $s->user,
                'TYPE' => fn (Server $s) => $s->type,
                'IDENTITY' => fn (Server $s) => $s->identity,
                'SSH_FROM' => fn (Server $s) => ($from = (array) $s->setting('firewall.sources.admin', [])) === [] ? null : implode(',', $from),
            ];
            $both = [];
            foreach ($group as $s) {
                $both[(string) Database::of($s)] ??= $s->name;
            }
            if (isset($both['mysql'], $both['mariadb'])) {
                throw new InvalidArgumentException("{$both['mysql']} (MySQL) and {$both['mariadb']} (MariaDB) are both on {$group[0]->host}, and one server can't have the two: Ubuntu removes one to install the other. Give both sites the same SERVER_KIT_n_DATABASE in .env.");
            }
            foreach ($fields as $key => $get) {
                $values = [];
                foreach ($group as $s) {
                    if (($v = $get($s)) !== null && $v !== '') {
                        $values[(string) $v][] = $s->name;
                    }
                }
                if (count($values) > 1) {
                    $lines = [];
                    foreach ($values as $value => $names) {
                        $lines[] = implode(' and ', $names)." say {$value}";
                    }
                    throw new InvalidArgumentException(implode(', ', array_map(fn (Server $s) => $s->name, $group))." are all {$group[0]->host}, one machine, but disagree about its {$key} (".implode('; ', $lines).'). Make SERVER_KIT_n_'.$key.' the same in each of those entries in .env.');
                }
            }
        }
    }

    /**
     * A vault's SFTP port is open to the servers that push to it: the ones whose BACKUP_TO names it. A BACKUP_TO
     * that names nothing, or a server that isn't a vault, is said here, so a typo doesn't leave a source locked out.
     *
     * @param  array<string, Server>  $servers
     * @return array<string, Server>
     */
    private static function withBackupSources(array $servers): array
    {
        $sources = [];
        foreach ($servers as $server) {
            $to = (string) $server->setting('backup_to', '');
            if ($to === '') {
                continue;
            }
            if (! isset($servers[$to]) || $servers[$to]->app !== 'vault') {
                throw new InvalidArgumentException("Server '{$server->name}' has BACKUP_TO={$to} (SERVER_KIT_n_BACKUP_TO in .env), which isn't a server of type sftp-backup. Name one, or remove the line.");
            }
            $sources[$to][] = $server->host;
            $config = $server->config;
            $config['backup_vault'] = ['name' => $to, 'provider' => $servers[$to]->setting('provider')];
            $servers[$server->name] = $server->withConfig($config);
        }
        foreach ($servers as $name => $server) {
            if ($server->app !== 'vault') {
                continue;
            }
            $addresses = [];
            foreach ($sources[$name] ?? [] as $host) {
                $addresses = [...$addresses, ...(FirewallPolicy::validAddress($host) ? [$host] : (Dns::resolve($host) ?? []))];
            }
            $config = $server->config;
            $config['firewall']['sources']['backup-sources'] = array_values(array_unique($addresses));
            $config['vault']['sources'] = array_keys(array_filter($servers, fn (Server $s) => $s->setting('backup_to') === $name));
            $config['vault']['source_providers'] = array_map(fn (string $source) => $servers[$source]->setting('provider'), array_combine($config['vault']['sources'], $config['vault']['sources']));
            $servers[$name] = $server->withConfig($config);
        }

        return $servers;
    }

    /**
     * Several web apps on one host (each its own entry, its own :PORT in URL): the firewall of each
     * opens the ports of all of them, so setup of any one leaves the same rules.
     *
     * @param  array<string, Server>  $servers
     * @return array<string, Server>
     */
    private static function withSharedPorts(array $servers): array
    {
        $ports = [];
        foreach ($servers as $server) {
            if ($server->app === 'laravel' && in_array('caddy', (array) $server->setting('standards.services', []), true)) {
                $ports[$server->host][Provision::sitePort($server)] = true;
            }
        }
        // A domain that serves plain http on a port from one app can't also forward that port from another.
        $plain = [];
        foreach ($servers as $server) {
            if ($server->app === 'laravel' && Provision::isPlain($server)) {
                $plain[$server->host][Provision::siteHost($server)][Provision::sitePort($server)] = true;
            }
        }
        foreach ($servers as $name => $server) {
            if ($server->app === 'laravel' && isset($plain[$server->host][Provision::siteHost($server)][(int) $server->setting('app.redirect_port', 80)])) {
                $config = $server->config;
                $config['app']['http_redirect'] = false;
                $servers[$name] = $server = $server->withConfig($config);
            }
            $extra = array_keys($ports[$server->host] ?? []);
            if ($server->app !== 'laravel' || ! in_array('caddy', (array) $server->setting('standards.services', []), true) || count($extra) < 2 && ($extra[0] ?? 443) === 443) {
                continue;
            }
            $config = $server->config;
            $have = array_map(fn ($r) => (string) $r['port'], (array) ($config['firewall']['rules'] ?? []));
            foreach ($extra as $port) {
                if (! in_array((string) $port, $have, true)) {
                    $config['firewall']['rules'][] = ['port' => (string) $port, 'proto' => 'tcp', 'from' => ['any'], 'comment' => 'caddy'];
                }
            }
            $servers[$name] = $server->withConfig($config);
        }

        return $servers;
    }

    /**
     * Select servers. Each selector is a server name, a tag, or 'all'.
     * No selectors = all servers.
     *
     * @param  list<string>  $selectors
     * @param  list<string>  $tags  servers must have every one of these tags
     * @return array<string, Server>
     */
    public function select(array $selectors = [], array $tags = []): array
    {
        $all = $this->all();

        if ($selectors === [] || in_array('all', $selectors, true)) {
            $picked = $all;
        } else {
            $picked = [];
            foreach ($selectors as $selector) {
                $matches = isset($all[$selector])
                    ? [$selector => $all[$selector]]
                    : array_filter($all, fn (Server $s) => $s->hasTag($selector));

                if ($matches === []) {
                    throw new InvalidArgumentException("No server or tag named '{$selector}'.".self::suggest($selector, $all));
                }
                $picked += $matches;
            }
        }

        foreach ($tags as $tag) {
            $picked = array_filter($picked, fn (Server $s) => $s->hasTag($tag));
        }

        return $picked;
    }

    public function find(string $name): Server
    {
        $all = $this->all();

        return $all[$name] ?? throw new InvalidArgumentException("No server named '{$name}'.".self::suggest($name, $all));
    }

    /**
     * " Did you mean test? Servers: website, test" for a mistyped name: the
     * closest name that starts the same or is a typo or two away.
     *
     * @param  array<string, Server>  $all
     */
    private static function suggest(string $typed, array $all): string
    {
        if ($all === []) {
            return ' No servers yet: composer server add';
        }
        $best = self::closest($typed, array_map('strval', array_keys($all)));

        return ($best !== null ? " Did you mean {$best}?" : '').' Servers: '.implode(', ', array_keys($all));
    }

    /** @param  list<string>  $names  the name closest to $typed: a prefix, or a typo or two away */
    private static function closest(string $typed, array $names): ?string
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($names as $name) {
            $distance = str_starts_with($name, strtolower($typed)) ? 0 : levenshtein(strtolower($typed), $name);
            if ($distance < $bestDistance && ($distance === 0 || $distance <= (strlen($name) >= 3 ? 2 : 1))) {
                [$best, $bestDistance] = [$name, $distance];
            }
        }

        return $best;
    }

    /** @param  array<string, mixed>  $entry */
    private function make(string $name, array $entry): Server
    {
        if (empty($entry['host'])) {
            throw new InvalidArgumentException("Server '{$name}' has no host.");
        }

        if ($this->requireUser && trim((string) ($entry['user'] ?? '')) === '') {
            throw new InvalidArgumentException("Server '{$name}' has no user to log in as: its SERVER_KIT_n_USER line is missing or empty in .env. Run: composer server edit {$name} --user=root (root for a new cloud server, or the user you log in as).");
        }

        $type = strtolower(trim((string) ($entry['type'] ?? ''))) ?: self::DEFAULT_TYPE;
        $types = (array) ($this->config['types'] ?? []);
        if (! isset($types[$type]) || ! is_array($types[$type])) {
            $renamed = ConfigFile::RENAMED_TYPES[$type] ?? null;
            throw new InvalidArgumentException("Server '{$name}' has type '{$type}'"
                .($renamed !== null ? ", which is now called '{$renamed}': change it in .env." : ", which isn't a type (".implode(', ', array_keys($types)).').'));
        }
        $def = $this->type($type);
        $app = (string) ($def['app'] ?? 'none');
        if (isset($entry['env_path'])) {
            throw new InvalidArgumentException("Server '{$name}' has SERVER_KIT_n_PATH in .env: the app folder is no longer set. It follows SERVER_KIT_n_SOURCE (a Python project: /srv/apps/<project>, a Laravel app: /var/www/<project>). Remove the SERVER_KIT_n_PATH line.");
        }
        $tags = $entry['tags'] ?? [];
        if (is_string($tags)) {
            $tags = array_values(array_filter(array_map('trim', explode(',', $tags))));
        }

        $web = $app === 'laravel' || in_array('http', (array) ($def['services'] ?? []), true);
        [$url, $forward] = self::urlAndForward($name, $entry['url'] ?? null, $app, $web, $type);

        $config = $this->resolveConfig($type, $entry['ssh_from'] ?? null, [
            'http_redirect' => $forward !== null ? true : null,   // :80,443 in the URL: the firewall opens that port, Caddy forwards it
            'redirect_port' => $forward,
            'database_password' => $entry['db_password'] ?? null,
            'queue_workers' => self::queueWorkers($name, $entry['queue_workers'] ?? null),
            'queues' => self::queues($name, $entry['queues'] ?? null),
            ...self::redis($name, $entry),
            'dns' => isset($entry['dns']) ? strtolower(trim((string) $entry['dns'])) : null,   // SERVER_KIT_n_DNS: certificates by DNS challenge (cloudflare)
            'dns_token' => $entry['dns_token'] ?? null,
            'basic_auth' => isset($entry['basic_auth']) && trim((string) $entry['basic_auth']) !== '' ? trim((string) $entry['basic_auth']) : null,   // SERVER_KIT_n_BASIC_AUTH=user:password in front of the whole site
        ], $entry['database'] ?? null, $name, self::pythonSettings($name, $entry));
        // The buses setup switches on: SERVER_KIT_n_INTERFACES=i2c,spi, and I2C and SPI for APT_INSTALL=GPIO
        // (asking for its libraries says the project uses them). Names are checked when setup uses them.
        $words = fn (string $key) => array_filter(preg_split('/[\s,]+/', strtolower((string) ($entry[$key] ?? ''))) ?: []);
        $interfaces = [...(in_array('gpio', $words('apt_install'), true) ? ['i2c', 'spi'] : []), ...$words('interfaces')];
        if ($interfaces !== []) {
            $config['pi']['interfaces'] = array_values(array_unique([...(array) ($config['pi']['interfaces'] ?? []), ...$interfaces]));
        }
        if (($software = Software::names($entry['software'] ?? null)) !== []) {
            // SERVER_KIT_n_SOFTWARE: recipes under 'software' in the config. Their PHP extensions (php-odbc...) join the app's.
            $config['software_use'] = $software;
            if ($app === 'laravel') {
                $recipes = array_filter(array_map(fn ($n) => $config['software'][$n] ?? null, $software), 'is_array');
                $config['standards']['php']['extensions'] = array_values(array_unique([
                    ...(array) ($config['standards']['php']['extensions'] ?? []),
                    ...Software::phpExtensions($recipes),
                ]));
            }
        }
        if (isset($entry['apt_install'])) {   // SERVER_KIT_n_APT_INSTALL: Ubuntu or Debian packages, on a Laravel server or a Python one
            $config['apt_install'] = self::aptPackages($name, (string) $entry['apt_install'], $app);
        }
        if (isset($entry['ibmi_host'])) {   // SERVER_KIT_n_IBMI_HOST: the IBM i the ODBC driver talks to, which health tries to reach
            $config['software_env']['ibmi_host'] = trim((string) $entry['ibmi_host']);
        }
        if (isset($entry['provider'])) {   // SERVER_KIT_n_PROVIDER: the hosting platform it is on (digitalocean, hetzner...)
            $config['provider'] = strtolower(trim((string) $entry['provider']));
        }
        if (isset($entry['security_contact'])) {   // SERVER_KIT_n_SECURITY_CONTACT: see SecurityTxt
            $config['security_contact'] = trim((string) $entry['security_contact']);
        }
        if (isset($entry['excuses'])) {   // SERVER_KIT_n_EXCUSE_CHECK: see Health\Excuse
            $config['excuses'] = array_filter((array) $entry['excuses'], 'is_array');
        }
        if (isset($entry['backup_to'])) {   // SERVER_KIT_n_BACKUP_TO: the vault (a server of type sftp-backup) it pushes backups to
            $config['backup_to'] = strtolower(trim((string) $entry['backup_to']));
        }
        if (isset($entry['home'])) {   // its lines are in another folder's .env (SERVER_KIT_PROJECTS)
            $config['home'] = (string) $entry['home'];
        }
        if (($source = self::source($name, $entry, $app, $web, $type)) !== null) {
            $config['source'] = $source;
        }
        // A project's page on a port of its own (SERVER_KIT_n_URL=pi.local:8080): the firewall opens it instead of the type's 80.
        if ($app === 'python' && ($pagePort = Provision::urlPort($entry['url'] ?? null)) !== null) {
            $config['python']['port'] = $pagePort;
            foreach ((array) ($config['firewall']['rules'] ?? []) as $i => $rule) {
                if (($rule['comment'] ?? '') === 'http') {
                    $config['firewall']['rules'][$i]['port'] = (string) $pagePort;
                }
            }
        }

        // Port 80 is closed unless the URL says :80,443 (an unencrypted port, then the encrypted one): it only forwards to the site.
        if ($app === 'laravel') {
            $config['app']['http_redirect'] = $forward !== null;
            $config['app']['redirect_port'] = $forward ?? 80;
        }

        return new Server(
            name: $name,
            host: (string) $entry['host'],
            user: isset($entry['user']) ? (string) $entry['user'] : null,
            port: (int) ($entry['port'] ?? 22),
            path: isset($entry['path']) ? rtrim((string) $entry['path'], '/') : self::appFolder($app, $name, $config['source'] ?? null),
            url: $url,
            app: $app,
            tags: $tags,
            identity: isset($entry['identity']) ? (string) $entry['identity'] : null,
            config: $config,
            branch: trim((string) ($entry['branch'] ?? '')) ?: 'main',
            type: $type,
            supported: (bool) ($def['supported'] ?? true),
        );
    }

    /**
     * SERVER_KIT_n_APT_INSTALL: apt packages for this server, comma separated. GPIO stands for what a Raspberry Pi project
     * that reads pins needs (a Python project only). A vault installs nothing but its own software.
     *
     * @return list<string>
     */
    private static function aptPackages(string $name, string $value, string $app): array
    {
        if (! in_array($app, ['laravel', 'python'], true)) {
            throw new InvalidArgumentException("Server '{$name}' has SERVER_KIT_n_APT_INSTALL in .env, but setup installs no extra packages on this type of server. Remove it: composer server edit {$name} --apt-install=-");
        }
        $packages = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $value) ?: [])));
        $bundles = Provision::APT_BUNDLES;
        foreach ($packages as $package) {
            if ($app !== 'python' && isset($bundles[strtoupper($package)])) {
                throw new InvalidArgumentException("Server '{$name}' has '{$package}' in SERVER_KIT_n_APT_INSTALL (.env): that group of packages is for a Raspberry Pi Python project. On this server list the packages by name, like ffmpeg or imagemagick.");
            }
        }
        $expanded = [];
        foreach ($packages as $package) {
            array_push($expanded, ...($bundles[strtoupper($package)] ?? [$package]));   // GPIO = its packages
        }
        $packages = $expanded;
        foreach ($packages as $package) {
            if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
                throw new InvalidArgumentException("Server '{$name}' has '{$package}' in SERVER_KIT_n_APT_INSTALL (.env): that isn't an apt package name. Use names like python3-smbus or ffmpeg, separated by commas.");
            }
        }

        return array_values(array_unique($packages));
    }

    /**
     * SERVER_KIT_n_REPO, _RUN_EVERY, _COMMAND and _SITE_PACKAGES: what a Python project says about itself.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, string|int|bool> python.* settings, only those given
     */
    private static function pythonSettings(string $name, array $entry): array
    {
        $python = [];
        if (isset($entry['run_every'])) {
            if (! ctype_digit((string) $entry['run_every'])) {
                throw new InvalidArgumentException("Server '{$name}' has run every '{$entry['run_every']}' (SERVER_KIT_n_RUN_EVERY in .env): use minutes as a whole number, 0 for a program that keeps running.");
            }
            $python['run_every'] = (int) $entry['run_every'];
        }
        if (isset($entry['command'])) {
            if (! preg_match('~^[A-Za-z0-9_][A-Za-z0-9_./ =:,-]*$~', (string) $entry['command']) || str_contains((string) $entry['command'], '..')) {
                throw new InvalidArgumentException("Server '{$name}' has command '{$entry['command']}' (SERVER_KIT_n_COMMAND in .env): use a file in the project and its options, like main.py or logger.py --fast.");
            }
            $python['command'] = (string) $entry['command'];
        }
        if (isset($entry['apt_install'])) {
            $packages = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $entry['apt_install']) ?: [])));
            $packages = array_merge(...array_map(fn ($p) => Provision::APT_BUNDLES[strtoupper($p)] ?? [$p], $packages));   // GPIO = its packages
            foreach ($packages as $package) {
                if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
                    throw new InvalidArgumentException("Server '{$name}' has '{$package}' in SERVER_KIT_n_APT_INSTALL (.env): that isn't an apt package name. Use names like python3-smbus, separated by commas.");
                }
            }
            $python['apt_install'] = array_values(array_unique($packages));
            $python['system_site_packages'] = true;   // the project is meant to use what was installed
        }
        if (isset($entry['site_packages'])) {
            $value = strtolower((string) $entry['site_packages']);
            if (! in_array($value, ['yes', 'no', 'true', 'false', '1', '0'], true)) {
                throw new InvalidArgumentException("Server '{$name}' has site packages '{$entry['site_packages']}' (SERVER_KIT_n_SITE_PACKAGES in .env): use yes or no.");
            }
            $python['system_site_packages'] = in_array($value, ['yes', 'true', '1'], true);
        }

        return $python;
    }

    /**
     * Where the app lives on the server, from its source (nobody picks it): a Python project in
     * /srv/apps/<project>, a Laravel app in /var/www/<project>. The project is the repository's or the
     * folder's name; with no source, this project's folder name. Null for a server with no app.
     */
    private static function appFolder(string $app, string $alias, ?string $source): ?string
    {
        if (! in_array($app, ['laravel', 'python'], true)) {
            return null;
        }
        $project = $source !== null ? Source::parse($source)->project(Project::path()) : null;

        if ($app === 'python') {
            return '/srv/apps/'.($project !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $project) ? $project : $alias);
        }

        return '/var/www/'.(trim((string) preg_replace('/[^a-z0-9.-]+/', '-', strtolower($project ?? basename(Project::path()))), '-') ?: 'app');
    }

    /**
     * SERVER_KIT_n_SOURCE (SERVER_KIT_n_REPO is the old name): a git address or a folder on this
     * computer, or null for this project's own git remote.
     *
     * @param  array<string, mixed>  $entry
     */
    private static function source(string $name, array $entry, string $app = 'laravel', bool $web = true, string $type = ''): ?string
    {
        $value = trim((string) ($entry['source'] ?? $entry['repo'] ?? ''));
        if ($value === '') {
            return null;
        }
        try {
            $parsed = Source::parse($value);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("Server '{$name}': {$e->getMessage()} (SERVER_KIT_n_SOURCE in .env)");
        }

        return $value;
    }

    /**
     * SERVER_KIT_n_URL as a whole address: https:// when missing, :443 when there is no port. http:// is plain (no
     * certificate) on the port it names. :80,443 is a site on 443 with port 80 forwarding to it; without it port 80
     * stays closed. A Pi's page is always plain http. A port only goes on a server with a web page.
     *
     * @return array{0: ?string, 1: ?int} the whole address, and the unencrypted port that forwards to it (80 in :80,443)
     */
    private static function urlAndForward(string $name, mixed $url, string $app, bool $web, string $type): array
    {
        $url = rtrim(trim((string) $url), '/');
        if ($url === '') {
            return [null, null];
        }
        try {
            if ($app === 'python') {
                $port = Provision::urlPort($url);
                if ($port !== null && ($port < 1 || $port > 65535)) {
                    throw new InvalidArgumentException("port {$port} in '{$url}': a port is 1 to 65535.");
                }
                if ($port !== null && ! $web) {
                    throw new InvalidArgumentException("a :PORT at the end of SERVER_KIT_n_URL is for apps with a web page, and a {$type} server opens no port but SSH. Remove :{$port}, or use the pi-python-http type");
                }

                return [str_contains($url, '://') ? $url : 'http://'.$url, null];
            }
            $parsed = Provision::parseUrl($url);
            if (! $web && preg_match('#:\d+(,\d+)?$#', $url)) {
                throw new InvalidArgumentException("a :PORT at the end of SERVER_KIT_n_URL is for apps with a web page, and a {$type} server opens no port but SSH. Remove the port, or use the pi-python-http type");
            }
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("Server '{$name}': {$e->getMessage()} (SERVER_KIT_n_URL in .env)");
        }

        return [$parsed['url'], $parsed['forward']];
    }

    /** SERVER_KIT_n_QUEUE_WORKERS: a whole number, or null when not set. */
    private static function queueWorkers(string $name, mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value !== '' && ! ctype_digit($value)) {
            throw new InvalidArgumentException("Server '{$name}' has queue workers '{$value}' (SERVER_KIT_n_QUEUE_WORKERS in .env): use a whole number, 0 for none.");
        }

        return $value === '' ? null : (string) (int) $value;
    }

    /**
     * SERVER_KIT_n_REDIS (valkey or none) and SERVER_KIT_n_REDIS_FOR (queue,cache,sessions).
     *
     * @return array{redis?: string, redis_for?: string}
     */
    private static function redis(string $name, array $entry): array
    {
        $settings = [];
        if (isset($entry['redis'])) {
            $settings['redis'] = strtolower(trim((string) $entry['redis']));
            if (! in_array($settings['redis'], [...array_keys(Redis::PROGRAMS), 'none'], true)) {
                throw new InvalidArgumentException("Server '{$name}' has SERVER_KIT_n_REDIS={$entry['redis']} in .env: use valkey (it works like Redis), or none.");
            }
        }
        if (isset($entry['redis_for'])) {
            try {
                $settings['redis_for'] = implode(',', Redis::parseUses((string) $entry['redis_for']));
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("Server '{$name}', SERVER_KIT_n_REDIS_FOR in .env: {$e->getMessage()}");
            }
        }

        return $settings;
    }

    /** SERVER_KIT_n_QUEUES: queue names by commas, highest priority first, or null when not set. */
    private static function queues(string $name, mixed $value): ?string
    {
        if (trim((string) $value) === '') {
            return null;
        }
        try {
            return implode(',', Provision::queueNames((string) $value));
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("Server '{$name}': {$e->getMessage()} (SERVER_KIT_n_QUEUES in .env)");
        }
    }

    /**
     * A type with 'like' resolved: the type it's like, with this one's settings laid over it.
     *
     * @return array<string, mixed>
     */
    public function type(string $type, array $seen = []): array
    {
        $def = (array) ($this->config['types'][$type] ?? []);
        $like = isset($def['like']) ? (string) $def['like'] : null;
        unset($def['like']);
        if ($like === null) {
            return $def;
        }
        if (in_array($like, [$type, ...$seen], true) || ! isset($this->config['types'][$like])) {
            throw new InvalidArgumentException("Type '{$type}' is like '{$like}', which "
                .(isset($this->config['types'][$like]) ? 'goes round in a circle.' : "isn't a type."));
        }

        return ConfigMerge::merge($this->type($like, [...$seen, $type]), $def);
    }

    /**
     * The settings for one server: everything in the config, with its type's
     * services, systems, checks, user and jobs. A server's own ssh_from
     * (SERVER_KIT_n_SSH_FROM) replaces the 'admin' firewall source, and its
     * database password (SERVER_KIT_n_DB_PASSWORD) sets app.database_password, and
     * SERVER_KIT_n_QUEUE_WORKERS and SERVER_KIT_n_QUEUES set app.queue_workers and app.queues.
     * The firewall rules are its services' ports.
     *
     * @param  array<string, mixed>  $app  app.* values from the server's own settings
     */
    public function resolveConfig(string $type, mixed $sshFrom = null, array $app = [], ?string $database = null, string $server = '', array $python = []): array
    {
        $config = $this->config;
        unset($config['servers'], $config['types']);

        $def = $this->type($type);
        if (isset($def['services'])) {
            $config['standards']['services'] = array_values((array) $def['services']);
        }
        // SERVER_KIT_n_DATABASE: this server's database instead of its type's (sqlite: none).
        $database = strtolower(trim((string) $database));
        if ($database !== '') {
            $known = [...array_keys(Database::SERVICES), 'sqlite'];
            if (! in_array($database, $known, true)) {
                throw new InvalidArgumentException("Server '{$server}' has database '{$database}' (SERVER_KIT_n_DATABASE in .env): use ".implode(', ', $known).'.');
            }
            $services = array_values(array_diff((array) ($config['standards']['services'] ?? []), array_keys(Database::SERVICES)));
            $config['standards']['services'] = $database === 'sqlite' ? $services : [...$services, $database];
        }
        if (($problem = Database::problem((array) ($config['standards']['services'] ?? []))) !== null) {
            throw new InvalidArgumentException("Type '{$type}' {$problem}");
        }
        if (isset($def['user'])) {
            $config['security']['user'] = (string) $def['user'];
        }
        if (isset($def['jobs'])) {
            $config['jobs'] = array_merge((array) ($config['jobs'] ?? []), (array) $def['jobs']);
        }
        $list = $def['check_list'] ?? (string) ($def['app'] ?? '');
        $config['health_checks'] = array_values(array_unique([
            ...(is_array($list) ? $list : (array) ($this->config['check_lists'][$list] ?? [])),
            ...(array) ($this->config['checks']['add'] ?? []),
        ]));

        if ($sshFrom !== null && ServerList::addresses($sshFrom) !== []) {
            $config['firewall']['sources']['admin'] = ServerList::addresses($sshFrom);
        }
        foreach ($app as $key => $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                $config['app'][$key] = trim((string) $value);
            }
        }
        foreach ($python as $key => $value) {
            $config['python'][$key] = $value;
        }

        return self::serviceRules($config);
    }

    /**
     * The firewall rules: the ports of the server's services (from 'services');
     * the first service to open a port has it.
     */
    private static function serviceRules(array $config): array
    {
        $config['firewall']['rules'] = [];
        $have = [];
        foreach ((array) ($config['standards']['services'] ?? []) as $service) {
            foreach (self::ports((array) ($config['services'][$service] ?? [])) as [$port, $proto, $from]) {
                if (! in_array($port, $have, true)) {
                    $config['firewall']['rules'][] = ['port' => $port, 'proto' => $proto, 'from' => $from, 'comment' => $service];
                    $have[] = $port;
                }
            }
        }

        // Caddy sends visitors who arrive over http to https: that needs port 80 open to anyone.
        if (in_array('caddy', (array) ($config['standards']['services'] ?? []), true) && ($config['app']['http_redirect'] ?? false) && ! in_array((string) ($config['app']['redirect_port'] ?? 80), $have, true)) {
            $config['firewall']['rules'][] = ['port' => (string) ($config['app']['redirect_port'] ?? 80), 'proto' => 'tcp', 'from' => ['any'], 'comment' => 'caddy'];
        }

        return $config;
    }

    /**
     * A service's ports: '443/tcp' => 'any', '3478' => ['admin', '10.0.0.0/8'].
     *
     * @return list<array{0: string, 1: string, 2: list<string>}> port, proto, sources
     */
    public static function ports(array $spec): array
    {
        $ports = [];
        foreach ($spec as $key => $from) {
            [$port, $proto] = array_pad(explode('/', (string) $key, 2), 2, 'any');
            $ports[] = [trim($port), strtolower(trim($proto)), array_values(array_map('strval', (array) $from))];
        }

        return $ports;
    }
}
