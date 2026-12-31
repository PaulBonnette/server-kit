<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Health\Checks\QueueWait;
use PaulBonnette\ServerKit\Health\Checks\RedisServer;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\Redis;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Valkey for queues, cache and sessions: the settings, the command's questions, the scripts and the health check. */
class RedisTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-redis-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents("{$this->dir}/.env", "APP_NAME=x\nSERVER_KIT_1_ALIAS=shop\nSERVER_KIT_1_TYPE=laravel-caddy\n");
        config(['server-kit.project' => $this->dir]);
        $this->sites();
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function sites(array $more = []): void
    {
        config(['server-kit.servers' => ['shop' => $more + ['host' => '203.0.113.9', 'user' => 'admin', 'type' => 'laravel-caddy', 'home' => $this->dir, 'source' => 'git@github.com:you/shop.git']]]);
    }

    private function site(array $more = []): Server
    {
        $this->sites($more);

        return (new ServerRepository((array) config('server-kit')))->all()['shop'];
    }

    /** Stands in for the server: keeps each script it gets, and answers by what is in it. */
    private function answers(string $current, string $switch = 'state=switched'): void
    {
        file_put_contents("{$this->dir}/ssh", <<<SH
            #!/bin/bash
            n=\$(ls {$this->dir}/sent.* 2>/dev/null | wc -l); f="{$this->dir}/sent.\$n"; cat > "\$f"
            if grep -q SK_WANT= "\$f"; then echo '{$switch}'
            elif grep -q requirepass "\$f"; then echo "step=Valkey 9.0.6"
            elif grep -q 'echo env=yes' "\$f"; then printf '{$current}'
            fi
            SH);
        chmod("{$this->dir}/ssh", 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], "{$this->dir}/ssh"));
    }

    private function sent(): string
    {
        return implode("\n", array_map(fn (string $file) => (string) file_get_contents($file), glob("{$this->dir}/sent.*") ?: []));
    }

    private function env(): string
    {
        return (string) file_get_contents("{$this->dir}/.env");
    }

    public function test_a_site_uses_its_database_until_env_says_otherwise(): void
    {
        $plain = $this->site();
        $this->assertNull(Redis::of($plain));
        $this->assertSame('', Redis::install($plain));
        $this->assertFalse((new RedisServer)->applies($plain));
        $this->assertStringNotContainsString('valkey-tools', Provision::laravel($plain));

        $server = $this->site(['redis' => 'Valkey']);
        $this->assertSame('valkey', Redis::of($server));
        $this->assertSame(['queue', 'cache'], Redis::uses($server));
        $this->assertTrue((new RedisServer)->applies($server));
        $script = Provision::laravel($server);
        $this->assertStringContainsString('valkey-server', $script);
        $this->assertStringContainsString('php-redis', $script);

        $this->assertSame(['queue', 'sessions'], Redis::uses($this->site(['redis' => 'valkey', 'redis_for' => 'sessions, queues'])));
        $this->assertNull(Redis::of($this->site(['redis' => 'none'])));
    }

    public function test_a_wrong_value_in_env_is_refused_with_what_works(): void
    {
        foreach ([[['redis' => 'redis'], 'use valkey'], [['redis' => 'valkey', 'redis_for' => 'mail'], 'use queue, cache, sessions']] as [$lines, $says]) {
            try {
                $this->site($lines);
                $this->fail('accepted: '.implode(',', $lines));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        }
    }

    public function test_it_is_closed_to_others_and_never_drops_a_job(): void
    {
        $script = Redis::install($this->site(['redis' => 'valkey']));
        foreach (['bind 127.0.0.1 -::1', 'protected-mode yes', 'requirepass $pass', 'maxmemory-policy volatile-lru', 'appendonly yes', 'databases 64'] as $line) {
            $this->assertMatchesRegularExpression('/^'.preg_quote($line, '/').'$/m', $script);
        }
    }

    public function test_the_scripts_are_valid(): void
    {
        $server = $this->site(['redis' => 'valkey']);
        foreach ([Redis::installAlone($server), Redis::current($server), Redis::switch($server, ['queue']), Redis::switch($server, []), Redis::undo($server), Redis::done($server)] as $script) {
            $bash = new Process(['bash', '-n'], input: $script);
            $this->assertSame(0, $bash->run(), $bash->getErrorOutput());
            if (preg_match("/<<'ROOT'\n(.*)\nROOT\$/sm", $script, $inner)) {
                $bash = new Process(['bash', '-n'], input: $inner[1]);
                $this->assertSame(0, $bash->run(), $bash->getErrorOutput());
            }
            if (preg_match("/<<'PHP'\n(.*?)\nPHP\$/sm", $script, $inner)) {
                $php = new Process(['php', '-l'], input: $inner[1]);
                $this->assertSame(0, $php->run(), $php->getOutput());
            }
        }
    }

    /** The app's .env on the server: one line changes, the rest and the file's mode stay. */
    public function test_a_line_in_the_apps_env_is_changed_in_place(): void
    {
        $functions = (string) (new \ReflectionMethod(Redis::class, 'env'))->invoke(null);
        $f = "{$this->dir}/app.env";
        file_put_contents($f, "A=1\n#CACHE_STORE=old\nCACHE_STORE=\"database\"\nXCACHE_STORE=2\nCACHE_STORE=file\n");
        chmod($f, 0640);
        $bash = new Process(['bash', '-s'], input: "f='{$f}'\n{$functions}\nput CACHE_STORE redis\nput REDIS_PASSWORD 'a&b\\1'\nget CACHE_STORE\nget REDIS_PASSWORD");
        $bash->run();
        $this->assertSame("redis\na&b\\1\n", $bash->getOutput(), $bash->getErrorOutput());
        $this->assertSame("A=1\n#CACHE_STORE=old\nCACHE_STORE=redis\nXCACHE_STORE=2\nREDIS_PASSWORD=a&b\\1\n", file_get_contents($f));
        clearstatcache();
        $this->assertSame(0640, fileperms($f) & 0777);
    }

    /** The program that tries the app, with a stand-in for Laravel: which caches it empties, and when. */
    public function test_the_cache_it_moves_to_is_emptied_once_all_else_works(): void
    {
        preg_match("/<<'PHP'\n(.*?)\nPHP\$/sm", Redis::switch($this->site(['redis' => 'valkey']), []), $program);
        mkdir("{$this->dir}/vendor");
        mkdir("{$this->dir}/bootstrap");
        file_put_contents("{$this->dir}/bootstrap/app.php", '<?php return new class { public function make($x) { return $this; } public function bootstrap() {} };');
        file_put_contents("{$this->dir}/vendor/autoload.php", <<<'PHP'
            <?php
            namespace Illuminate\Support\Facades {
                class Queue { public static function connection() { return new self; } public function size() { if (getenv('BROKEN')) { throw new \RuntimeException('no table'); } return 0; } }
                class Cache {
                    private static array $kept = [];
                    public static function store() { return new self; }
                    public function put($k, $v, $s) { self::$kept[$k] = $v; }
                    public function get($k) { return self::$kept[$k] ?? null; }
                    public function forget($k) { unset(self::$kept[$k]); }
                    public function flush() { echo "\nemptied=yes\n"; }
                }
            }
            namespace {
                function config($key) {
                    [$q, $c, $s] = explode('|', getenv('SK_WANT'));
                    return ['queue.default' => $q, 'cache.default' => $c, 'session.driver' => $s, "cache.stores.{$c}.driver" => $c][$key] ?? null;
                }
            }
            PHP);
        $try = function (string $cache, array $env) use ($program) {
            $php = new Process(['php'], $this->dir, ['SK_DO' => 'try', 'SK_WANT' => "database|{$cache}|file"] + $env, $program[1]);
            $php->run();

            return $php->getOutput();
        };
        foreach (['database', 'file'] as $cache) {
            $out = $try($cache, ['SK_EMPTY' => 'yes']);
            $this->assertStringContainsString('emptied=yes', $out, $cache);
            $this->assertStringContainsString('works=yes', $out);
        }
        $this->assertStringNotContainsString('emptied', $try('database', []), 'the cache stays where it is');
        $shared = $try('memcached', ['SK_EMPTY' => 'yes']);
        $this->assertStringNotContainsString('emptied', $shared, 'other sites may use it');
        $this->assertStringContainsString('works=yes', $shared);
        $broken = $try('database', ['SK_EMPTY' => 'yes', 'BROKEN' => '1']);
        $this->assertStringNotContainsString('emptied', $broken, 'nothing is switched, so nothing is emptied');
        $this->assertStringContainsString('error=no table', $broken);
    }

    public function test_it_asks_installs_switches_and_saves_the_choice(): void
    {
        $this->answers('env=yes\nqueue=database\ncache=database\nsessions=database\nours=no\n');
        $this->artisan('server:redis', ['--server' => 'shop'])
            ->expectsOutputToContain('Laravel database (enough for most websites)')
            ->expectsQuestion('Choose', '1')
            ->expectsOutputToContain('Queues, cache and sessions (signs everyone out once)')
            ->expectsQuestion('Choose', '1')
            ->expectsConfirmation('Install it on shop and switch the app over now?', 'yes')
            ->expectsOutputToContain('shop uses Valkey for queues, cache and sessions.')
            ->expectsOutputToContain('Everyone has to log in again')
            ->assertSuccessful();
        $this->assertStringContainsString("SERVER_KIT_1_REDIS=valkey\n", $this->env());
        $this->assertStringContainsString("SERVER_KIT_1_REDIS_FOR=queue,cache,sessions\n", $this->env());
    }

    public function test_the_database_needs_nothing_and_a_no_changes_nothing(): void
    {
        $this->answers('env=yes\nqueue=database\ncache=database\nsessions=database\nours=no\n');
        $before = $this->env();
        $this->artisan('server:redis', ['--server' => 'shop'])->expectsQuestion('Choose', '0')
            ->expectsOutputToContain('Nothing to install')->assertSuccessful();
        $this->artisan('server:redis', ['--server' => 'shop'])->expectsQuestion('Choose', '1')->expectsQuestion('Choose', '0')
            ->expectsConfirmation('Install it on shop and switch the app over now?', 'no')
            ->expectsOutputToContain('Nothing was changed')->assertSuccessful();
        $this->assertSame($before, $this->env());
        $this->assertStringNotContainsString('requirepass', $this->sent());
    }

    public function test_when_the_switch_is_refused_the_choice_is_not_saved(): void
    {
        $this->answers('env=yes\nqueue=database\ncache=database\nsessions=database\nours=no\n', 'error=jobs still wait');
        $before = $this->env();
        $this->artisan('server:redis', ['--server' => 'shop', '--use' => 'valkey', '--no-interaction' => true])
            ->expectsOutputToContain('jobs still wait')->assertFailed();
        $this->assertSame($before, $this->env());
    }

    public function test_back_to_the_database(): void
    {
        file_put_contents("{$this->dir}/.env", "SERVER_KIT_1_REDIS=valkey\nSERVER_KIT_1_REDIS_FOR=queue,cache\n", FILE_APPEND);
        $this->sites(['redis' => 'valkey']);
        $this->answers('env=yes\nqueue=redis\ncache=redis\nsessions=database\nours=yes\n');
        $this->artisan('server:redis', ['--server' => 'shop', '--use' => 'none', '--no-interaction' => true])
            ->expectsOutputToContain('uses what it used before')->assertSuccessful();
        $this->assertStringNotContainsString('REDIS', $this->env());
    }

    public function test_a_redis_of_the_users_own_is_left_alone(): void
    {
        $this->answers('env=yes\nqueue=redis\ncache=redis\nsessions=database\nours=no\n');
        $this->artisan('server:redis', ['--server' => 'shop', '--use' => 'none', '--no-interaction' => true])
            ->expectsOutputToContain("a Redis that server-kit didn't set up")->assertSuccessful();
        $this->assertStringNotContainsString('SK_WANT=', $this->sent());
    }

    public function test_wrong_options_are_refused_before_the_server_is_asked(): void
    {
        $this->answers('');
        foreach ([
            [['--use' => 'redis'], 'use valkey'],
            [['--use' => 'valkey', '--for' => 'mail'], "isn't something it can handle"],
            [['--for' => 'cache'], '--for goes with --use=valkey'],
            [['--no-interaction' => true], '--use=valkey --for=queue,cache'],
        ] as [$options, $says]) {
            $this->artisan('server:redis', ['--server' => 'shop'] + $options)->expectsOutputToContain($says)->assertFailed();
        }
        $this->assertSame('', $this->sent());
    }

    private function check(array $says, string $for = 'queue,cache'): Result
    {
        $fine = ['read' => 'yes', 'unit' => 'active', 'queue' => 'redis', 'cache' => 'redis', 'sessions' => 'database', 'answer' => 'PONG', 'used_memory' => 2097152, 'maxmemory' => 104857600, 'aof_last_write_status' => 'ok'];
        $lines = array_filter($says + $fine, fn ($value) => $value !== null);

        return (new RedisServer)->evaluate($this->site(['redis' => 'valkey', 'redis_for' => $for]), new Output(implode("\n", array_map(fn ($key, $value) => "{$key}={$value}", array_keys($lines), $lines)), 0));
    }

    public function test_health_says_what_is_wrong_with_it(): void
    {
        $fine = $this->check([]);
        $this->assertSame([Status::Ok, 'Valkey: queues and cache, 2 of 100 MB'], [$fine->status, $fine->message]);
        foreach ([
            [['unit' => 'missing'], Status::Fail, "isn't installed"],
            [['unit' => 'failed'], Status::Fail, "isn't running: the site fails without it"],
            [['outside' => '0.0.0.0:6379'], Status::Fail, 'listens to others'],
            [['answer' => 'NOAUTH Authentication required.'], Status::Fail, "doesn't let the app in"],
            [['aof_last_write_status' => 'err'], Status::Fail, "can't write to the disk"],
            [['used_memory' => 99000000], Status::Warn, '94% full'],
            [['used_memory' => 99000000, 'refused' => 3], Status::Fail, 'refused to take more'],
            [['cache' => 'database'], Status::Warn, "doesn't use Valkey for cache yet"],
            [['queue' => 'database', 'cache' => 'file', 'answer' => 'NOAUTH'], Status::Warn, "the app doesn't use Valkey yet"],
            [['app' => 'none'], Status::Ok, 'no app deployed yet'],
            [['read' => null], Status::Warn, 'could not ask Valkey'],
        ] as [$says, $status, $message]) {
            $result = $this->check($says);
            $this->assertSame($status, $result->status, $message);
            $this->assertStringContainsString($message, $result->message);
        }
        $this->assertStringContainsString('no job is taken or done', $this->check(['unit' => 'failed'], 'queue')->message);
    }

    public function test_queue_wait_reads_these_queues_too(): void
    {
        $says = fn (string $lines) => (new QueueWait)->evaluate($this->site(['redis' => 'valkey']), new Output("workers=1\ndriver=redis\ndefault=default\n{$lines}read=yes", 0));
        $this->assertSame(Status::Ok, $says('')->status);
        $late = $says("wait=7200 3 emails\n");
        $this->assertSame(Status::Warn, $late->status);
        $this->assertStringContainsString('emails: 3 jobs waiting', $late->message);
        $this->assertSame(Status::Skip, $says("unknown=yes\n")->status, 'an old Laravel');
    }
}
