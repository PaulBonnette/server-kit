<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\AppProcesses;
use PaulBonnette\ServerKit\Health\Checks\QueueWait;
use PaulBonnette\ServerKit\Health\Checks\QueueWorkers;
use PaulBonnette\ServerKit\Health\Checks\Scheduler;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Queue workers and the scheduler: whose they are, and whether jobs wait. */
class QueueTest extends TestCase
{
    private string $dir;

    /** @var list<Process> */
    private array $started = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-queue-'.getmypid().'-'.bin2hex(random_bytes(3));
        foreach (['shop/releases/1', 'shop-new', 'else'] as $folder) {
            mkdir("{$this->dir}/{$folder}", 0755, true);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->started as $process) {
            $process->stop(0);
        }
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function app(string $folder, bool $shares, array $config = []): Server
    {
        return $this->server(['path' => "{$this->dir}/{$folder}"], $config)->withConfig(['shares_server' => $shares] + $this->server([], $config)->config);
    }

    /** A program that looks like a worker: started in $in, with $arguments. */
    private function start(string $in, string ...$arguments): int
    {
        $process = new Process(['bash', '-c', 'exec -a "$0" sleep 30', implode(' ', $arguments)], "{$this->dir}/{$in}");
        $process->start();
        $this->started[] = $process;
        usleep(150000);

        return (int) $process->getPid();
    }

    private function bash(string $script): string
    {
        $process = new Process(['bash', '-s'], null, null, "asroot() { \"\$@\"; }\n{$script}");
        $process->run();

        return trim($process->getOutput());
    }

    /** Another site's workers must not hide that this one's have stopped. */
    public function test_with_more_apps_on_a_server_only_its_own_workers_count(): void
    {
        $word = 'artisan-'.bin2hex(random_bytes(4));   // not a real worker of this computer
        $shop = $this->start('shop/releases/1', $word);
        $new = $this->start('shop-new', $word);
        $named = $this->start('else', "php {$this->dir}/shop/{$word}");   // Supervisor, started from anywhere
        $all = [$shop, $new, $named];
        sort($all);

        $ours = function (Server $server) use ($word) {
            $pids = array_map(intval(...), array_filter(explode("\n", $this->bash(AppProcesses::script($server)."ours '[a]".substr($word, 1)."'"))));
            sort($pids);

            return $pids;
        };
        $mine = [$shop, $named];
        sort($mine);
        $this->assertSame($mine, $ours($this->app('shop', true)));
        $this->assertSame([$new], $ours($this->app('shop-new', true)), 'its name starts the same');
        $this->assertSame([], $ours($this->app('else/none', true)));
        $this->assertSame($all, $ours($this->app('shop', false)), 'the only app on the server: every worker is its own');
    }

    public function test_a_server_knows_when_it_is_shared(): void
    {
        $config = (array) config('server-kit');
        $site = fn (string $name, string $host) => ['host' => $host, 'user' => 'admin', 'type' => 'laravel-caddy', 'source' => "git@github.com:you/{$name}.git", 'url' => "{$name}.example.com"];
        $config['servers'] = ['shop' => $site('shop', '203.0.113.9'), 'blog' => $site('blog', '203.0.113.9'), 'alone' => $site('alone', '203.0.113.10')];
        $shares = array_map(fn (Server $s) => (bool) $s->setting('shares_server', false), (new ServerRepository($config))->all());
        $this->assertSame(['shop' => true, 'blog' => true, 'alone' => false], $shares);
    }

    public function test_the_scheduler_line_must_be_this_apps_own(): void
    {
        $line = fn (string $app) => "* * * * * umask 007; cd '{$this->dir}/{$app}'/current 2>/dev/null || cd '{$this->dir}/{$app}'; php artisan schedule:run";
        $count = fn (Server $server, string $lines) => (int) $this->bash("printf '%s\\n' ".escapeshellarg($lines).' | '.AppProcesses::lines($server).' | grep -c .');
        $this->assertSame(1, $count($this->app('shop', true), $line('shop')));
        $this->assertSame(1, $count($this->app('shop', true), "* * * * * cd {$this->dir}/shop && php artisan schedule:run"), 'written by hand');
        $this->assertSame(0, $count($this->app('shop', true), $line('shop-new')));
        $this->assertSame(1, $count($this->app('shop', false), $line('shop-new')), 'the only app');

        $script = (string) (new Scheduler)->command($this->app('shop', true));
        $check = new Process(['bash', '-n'], input: $script);
        $check->run();
        $this->assertSame('', $check->getErrorOutput());
        $this->assertSame(Status::Fail, (new Scheduler)->evaluate($this->app('shop', true), new Output("cron=0\nworker=0"))->status);
    }

    public function test_workers(): void
    {
        $server = $this->server(config: ['app.queue_workers' => 2]);
        $this->assertSame([Status::Ok, '2 queue workers running'], [($r = (new QueueWorkers)->evaluate($server, new Output('2')))->status, $r->message]);
        $few = (new QueueWorkers)->evaluate($server, new Output('1'));
        $this->assertSame([Status::Fail, '1 queue worker running (expected 2)'], [$few->status, $few->message]);
        $this->assertStringContainsString("'server-kit-queue-web@*'", (string) $few->hint);
    }

    private function waits(string $output, array $config = []): Result
    {
        return (new QueueWait)->evaluate($this->server(config: $config), new Output($output));
    }

    public function test_jobs_that_wait_too_long(): void
    {
        $app = "workers=1\ndriver=database\ndefault=default\nread=yes\n";
        $one = ['app.queue_workers' => 1, 'app.queues' => 'default,mail'];
        $this->assertSame([Status::Ok, 'no jobs waiting'], [($r = $this->waits($app, $one))->status, $r->message]);
        $this->assertSame([Status::Ok, '3 waiting, none for long'], [($r = $this->waits($app."wait=20 3 default\n", $one))->status, $r->message]);

        $lost = $this->waits($app."wait=11000 12 emails\nwait=5 1 default\n", $one);
        $this->assertSame([Status::Warn, 'emails: 12 jobs waiting, the oldest for 3 hours'], [$lost->status, $lost->message]);
        $this->assertStringContainsString('SERVER_KIT_n_QUEUES=default,mail,emails', (string) $lost->hint);

        $slow = $this->waits($app."wait=660 1 mail\n", $one);
        $this->assertSame('mail: 1 job waiting for 11 minutes', $slow->message);
        $this->assertStringContainsString('SERVER_KIT_n_QUEUE_WORKERS=2', (string) $slow->hint);

        $none = $this->waits(str_replace('workers=1', 'workers=0', $app)."wait=90000 4 default\n");
        $this->assertSame([Status::Warn, 'default: 4 jobs waiting, the oldest for 25 hours'], [$none->status, $none->message]);
        $this->assertStringContainsString('SERVER_KIT_n_QUEUE_WORKERS=1', (string) $none->hint, 'no worker at all');

        $this->assertSame(Status::Ok, $this->waits($app."wait=660 1 mail\n", $one + ['app.queue_max_wait' => '1 hour'])->status);
    }

    public function test_queues_that_cannot_say_how_long(): void
    {
        $this->assertSame(Status::Skip, $this->waits("workers=1\ndriver=redis\ndefault=default\nread=yes")->status);
        $this->assertSame(Status::Ok, $this->waits("workers=0\ndriver=sync\nread=yes")->status);
        $this->assertSame(Status::Skip, $this->waits('NO-APP=yes')->status);
        $this->assertSame([Status::Warn, "the app couldn't be asked which jobs wait: no such table"], [($r = $this->waits("workers=1\nerror=no such table"))->status, $r->message]);
    }

    public function test_the_question_to_the_app_is_right_php_and_shell(): void
    {
        $script = (string) (new QueueWait)->command($this->app('shop', true));
        $shell = new Process(['bash', '-n'], input: $script);
        $shell->run();
        $this->assertSame('', $shell->getErrorOutput());
        $this->assertSame(1, preg_match("/<<'PHP'\n(.*)\nPHP$/s", $script, $m));
        $php = new Process(['php', '-l'], input: $m[1]);
        $php->run();
        $this->assertTrue($php->isSuccessful(), $php->getOutput());
        $this->assertSame('NO-APP=yes', $this->bash($script), 'nothing deployed yet');
    }
}
