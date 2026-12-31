<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Redis;
use PaulBonnette\ServerKit\Ssh\Ssh;

/**
 * What handles a site's queues and cache: its database, or Valkey, which works like Redis. Asks, installs what is needed, switches the app
 * over (and back, when the site stops answering) and writes the choice in .env, where setup and deploy find it.
 */
class RedisCommand extends Command
{
    use FirstServer;
    use PicksFromLists;
    use RemoteSteps;
    use SwitchesRedis;
    use Targets;

    protected $signature = 'server:redis
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--use= : valkey, or none (the app\'s database); doesn\'t ask}
        {--for= : What it handles: queue, cache and sessions, with commas (default: queue,cache)}';

    protected $description = 'Choose what handles queues and cache: the database or Valkey (works like Redis); installs it and switches the app';

    /** The answers to "What should it handle?", in this order. */
    private const HANDLES = [
        'queue,cache' => 'Queues and cache (recommended)',
        'queue,cache,sessions' => 'Queues, cache and sessions (signs everyone out once)',
        'cache' => 'Only cache',
        'queue' => 'Only queues',
    ];

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'redis')) {
            return self::FAILURE;
        }
        if ($server->app !== 'laravel' || $server->path === null) {
            $this->components->error("{$server->name} is a {$server->type} server: this is for a Laravel app's queues and cache.");

            return self::FAILURE;
        }
        $use = $this->option('use') === null ? null : strtolower(trim((string) $this->option('use')));
        $for = $this->option('for');
        if (($problem = self::problem($use, $for)) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }
        $asks = $use === null;
        if ($asks && ! $this->input->isInteractive()) {
            $this->components->error("Without a terminal, say what to use: composer server redis --server={$server->name} --use=valkey --for=queue,cache");

            return self::FAILURE;
        }

        $out = $this->remote($ssh, $server, Redis::current($server));
        if ($out === null) {
            return self::FAILURE;
        }
        $now = self::pairs($out);
        $program = Redis::of($server);

        $use ??= $this->pick('Queues and caching database (in-memory database engine for large websites)', [
            'none' => 'Laravel database (enough for websites w/o logins)',
            'valkey' => 'Valkey (in-memory, like Redis, installed and updated from Ubuntu)',
        ], $program ?? 'none', $program ?? 'none');

        if ($use === 'none') {
            return $this->backToDatabase($ssh, $server, $now, $asks);
        }
        $label = Redis::PROGRAMS[$use]['name'];
        if ($for === null) {
            $current = $program === null ? 'queue,cache' : implode(',', Redis::uses($server));
            $for = $asks ? $this->pick("What should {$label} handle?", self::HANDLES + (isset(self::HANDLES[$current]) ? [] : [$current => 'As now: '.Redis::said(Redis::parseUses($current))]), $current) : $current;
        }
        $uses = Redis::parseUses($for);
        if ($asks) {
            $this->newLine();
            if (! $this->confirm("Install it on {$server->name} and switch the app over now?", true)) {
                $this->line('  Nothing was changed.');

                return self::SUCCESS;
            }
        }

        $server = self::with($server, $use, $uses);
        $this->newLine();
        if ($this->remote($ssh, $server, Redis::installAlone($server), timeout: 1200) === null) {
            return self::FAILURE;
        }
        $state = $this->switchRedis($ssh, $server, $uses);
        if ($state === null) {
            return self::FAILURE;
        }
        $this->save($server, ['REDIS' => $use, 'REDIS_FOR' => implode(',', $uses)]);
        $said = Redis::said($uses);
        $this->line($state === 'not-deployed'
            ? "  <fg=green>✓</> {$label} is ready. The app isn't on {$server->name} yet: the first deploy makes it use {$label} for {$said}."
            : "  <fg=green>✓</> {$server->name} uses {$label} for {$said}".($state === 'already' ? ' (it did already).' : '.'));
        if ($state === 'switched' && in_array('sessions', $uses, true) && ($now['sessions'] ?? '') !== 'redis') {
            $this->line('  <fg=yellow>!</> Everyone has to log in again, once.');
        }
        if (in_array('queue', $uses, true) && (int) $server->setting('app.queue_workers', 0) === 0) {
            $this->line("  <fg=yellow>!</> server-kit runs no queue worker here. If the app has jobs and you run none yourself, add SERVER_KIT_n_QUEUE_WORKERS=1 to its lines in .env, then: composer server setup --server={$server->name} --only=app");
        }
        $this->line("  Check it: composer server health --server={$server->name} --check=redis,queue,queue-wait");

        return self::SUCCESS;
    }

    /** @param  array<string, string>  $now */
    private function backToDatabase(Ssh $ssh, Server $server, array $now, bool $asks): int
    {
        $program = Redis::of($server);
        $on = array_keys(array_filter(Redis::USES, fn (string $said, string $use) => ($now[$use] ?? '') === 'redis', ARRAY_FILTER_USE_BOTH));
        $this->newLine();
        if ($on === [] || ($program === null && ($now['ours'] ?? 'no') === 'no')) {
            $program !== null && $this->save($server, ['REDIS' => null, 'REDIS_FOR' => null]);
            $this->line($on === []
                ? "  <fg=green>✓</> {$server->name} uses its database for queues and cache. Nothing to install."
                : "  <fg=yellow>!</> The app on {$server->name} uses a Redis that server-kit didn't set up, for ".Redis::said($on).'. Nothing was changed: its .env says which.');

            return self::SUCCESS;
        }
        if ($asks && ! $this->confirm("{$server->name} uses ".Redis::label($server).' for '.Redis::said($on).'. Go back to what it used before'.(in_array('sessions', $on, true) ? ' (everyone has to log in again)' : '').'?', false)) {
            $this->line('  Nothing was changed.');

            return self::SUCCESS;
        }
        if ($this->switchRedis($ssh, $server, []) === null) {
            return self::FAILURE;
        }
        $this->save($server, ['REDIS' => null, 'REDIS_FOR' => null]);
        $label = Redis::label($server);
        $this->line("  <fg=green>✓</> {$server->name} uses what it used before, without {$label}.");
        $this->line("  {$label} stays installed: another site may use it.");

        return self::SUCCESS;
    }

    /** What is wrong with --use and --for, or null. */
    private static function problem(?string $use, ?string $for): ?string
    {
        if ($use !== null && ! in_array($use, [...array_keys(Redis::PROGRAMS), 'none'], true)) {
            return "--use={$use} isn't one of them: use valkey (it works like Redis), or none.";
        }
        if ($for === null) {
            return null;
        }
        if ($use === null || $use === 'none') {
            return '--for goes with --use=valkey.';
        }
        try {
            Redis::parseUses($for);
        } catch (InvalidArgumentException $e) {
            return "--for: {$e->getMessage()}";
        }

        return null;
    }

    /** @param  list<string>  $uses */
    private static function with(Server $server, string $use, array $uses): Server
    {
        $config = $server->config;
        $config['app']['redis'] = $use;
        $config['app']['redis_for'] = implode(',', $uses);

        return $server->withConfig($config);
    }

    /** @param  array<string, string|null>  $values  null: the line goes */
    private function save(Server $server, array $values): void
    {
        $file = EnvFile::pathFor($this->laravel, $server);
        $text = $before = is_readable($file) ? (string) file_get_contents($file) : '';
        if (! EnvFile::hasServerValue($text, $server->name, 'ALIAS')) {
            $this->line("  <fg=yellow>!</> {$server->name} isn't in .env, so the choice wasn't saved: set 'redis' under 'app' where the server is defined.");

            return;
        }
        // Every server uses one, by config/server-kit.php: then "none" has to be said.
        if ($values['REDIS'] === null && ! in_array(config('server-kit.app.redis'), [null, '', 'none'], true)) {
            $values['REDIS'] = 'none';
        }
        foreach ($values as $key => $value) {
            $text = ($value === null ? EnvFile::removeServerValue($text, $server->name, $key) : EnvFile::setServerValue($text, $server->name, $key, $value)) ?? $text;
        }
        if ($text === $before) {
            return;
        }
        if (@file_put_contents($file, $text) === false) {
            $this->components->error("Couldn't write {$file}. Check that it is writable: ls -l {$file}");

            return;
        }
        $this->line('  <fg=green>✓</> .env: '.implode(', ', array_map(fn (string $key, ?string $value) => $value === null ? "{$key} line removed" : "{$key}={$value}", array_keys($values), $values)));
    }
}
