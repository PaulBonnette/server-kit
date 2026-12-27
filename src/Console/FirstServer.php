<?php

namespace PaulBonnette\ServerKit\Console;

use Dotenv\Dotenv;
use InvalidArgumentException;
use PaulBonnette\ServerKit\ConfigFile;
use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Before any server:* command: with no server in .env yet, ask for the first
 * one and save it, so the command can carry on with it. `server:add` asks the
 * same questions for the next ones.
 */
trait FirstServer
{
    /** A wrong server name or option: one line saying what's wrong, not a stack trace. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            ServerRepository::readable((array) config('server-kit', []));

            return parent::execute($input, $output);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);

        // With a mistake in .env there may be servers that weren't read: execute() says what is wrong instead.
        $config = (array) config('server-kit', []);
        $mistake = isset($config['projects_problem']) || isset($config['env_problem']);
        if ($input->isInteractive() && ! $mistake && (array) ($config['servers'] ?? []) === []) {
            $this->newLine();
            $this->line("No servers yet. Let's add the first one.");
            $this->newLine();
            $this->addServer();
        }
    }

    /**
     * Ask for what's not given, save it to .env and load it. Null when .env
     * couldn't be written.
     *
     * @param  array{host?: ?string, name?: ?string, user?: ?string, type?: ?string}  $given
     */
    private function addServer(array $given = []): ?string
    {
        $known = (array) config('server-kit.servers', []);
        $hosts = array_map(fn ($s) => (string) ($s['host'] ?? ''), $known);

        $host = trim((string) ($given['host'] ?? ''));
        while (! self::validHost($host)) {
            $host = trim((string) $this->ask("Server's IP address or domain"));
        }
        if (($other = array_search($host, $hosts, true)) !== false
            && ! $this->confirm("{$host} is already in .env as {$other}. Add it again under another name?", false)) {
            return null;
        }

        $name = strtolower(trim((string) ($given['name'] ?? '')));
        while (($problem = Server::aliasProblem($name) ?? (isset($known[$name]) ? "{$name} is taken." : null)) !== null) {
            if ($name !== '') {
                $this->line("  <fg=yellow>!</> {$problem}");
            }
            $name = strtolower(trim((string) $this->ask('Alias for it, like website or staging (lowercase letters and digits; also its database name)')));
        }

        $type = strtolower(trim((string) ($given['type'] ?? '')));
        $types = array_keys((array) config('server-kit.types', []));
        if ($type === '') {
            $type = count($types) === 1 || ! $this->input->isInteractive()
                ? ($types[0] ?? 'laravel-caddy')
                : (string) $this->choice('What kind of server is it?', array_combine($types, array_map(
                    fn ($t) => (string) (config("server-kit.types.{$t}.about") ?? $t).(config("server-kit.types.{$t}.supported", true) ? '' : ' (not yet supported)'),
                    $types,
                )));
        }

        $user = trim((string) ($given['user'] ?? ''));
        if ($user === '') {
            $user = trim((string) $this->ask('Log in as (a new cloud server: root)', 'root'));
        }

        $env = EnvFile::path($this->laravel);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        [$content, $n] = EnvFile::addServer($content, ['ALIAS' => $name, 'TYPE' => $type, 'HOST' => $host, 'USER' => $user]);

        if (@file_put_contents($env, $content) === false) {
            $this->components->warn("Couldn't write .env. Add these lines to it:\n  SERVER_KIT_{$n}_ALIAS={$name}\n  SERVER_KIT_{$n}_TYPE={$type}\n  SERVER_KIT_{$n}_HOST={$host}\n  SERVER_KIT_{$n}_USER={$user}");
            self::loadServersFrom($content);

            return null;
        }
        $this->components->task(".env: SERVER_KIT_{$n}_* saved ({$name})", fn () => true);
        self::loadServersFrom($content);

        // The first time: the project's short settings file, where changes go.
        $config = $this->laravel->configPath('server-kit.php');
        if (! is_file($config) && is_dir(dirname($config)) && @file_put_contents($config, ConfigFile::text()) !== false) {
            $this->components->task('config/server-kit.php written: for what this project changes (every setting: composer server config --all)', fn () => true);
        }

        return $name;
    }

    /** Refresh the configured servers from .env text (after server-kit changed .env). */
    protected static function loadServersFrom(string $content, ?string $home = null): void
    {
        // $home: the text is a listed folder's .env (SERVER_KIT_PROJECTS), read as such.
        $servers = $home === null || $home === '' ? ServerList::fromEnv(Dotenv::parse($content)) : MergeProjects::entries($home, $content);
        config(['server-kit.servers' => $servers + (array) config('server-kit.servers', [])]);
    }

    private static function validHost(string $host): bool
    {
        return FirewallPolicy::validAddress($host) && ! str_contains($host, '/')
            || (bool) preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/i', $host);
    }
}
