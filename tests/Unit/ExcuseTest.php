<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Excuse;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Tests\TestCase;

/** An admin may lower a check's failure, but only with a reason, and health keeps showing it. */
class ExcuseTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-excuse-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents("{$this->dir}/.env", "APP_NAME=x\n".\PaulBonnette\ServerKit\Console\EnvFile::NOTICE."\nSERVER_KIT_SSH_FROM=203.0.113.7\nSERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=admin\nSERVER_KIT_1_SOURCE=git@github.com:you/shop.git\n\nOTHER=1\n");
        $this->app->useEnvironmentPath($this->dir);
        config(['server-kit.check_lists.laravel' => [ExcuseFails::class, ExcuseWarns::class, ExcusePasses::class, ExcuseLeaks::class], 'server-kit.checks.add' => []]);
        $this->load();
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function load(string $more = ''): void
    {
        $env = (string) file_get_contents("{$this->dir}/.env").$more;
        config(['server-kit.servers' => ServerList::fromEnv(Dotenv::parse($env))]);
    }

    /** @return array{0: int, 1: string} */
    private function run_(string $command, array $options = []): array
    {
        $this->app->forgetInstance(\PaulBonnette\ServerKit\Servers\ServerRepository::class);
        $code = Artisan::call($command, $options + ['--no-interaction' => true]);

        return [$code, Artisan::output()];
    }

    private function excuse(array $options): array
    {
        return $this->run_('server:excuse', $options);
    }

    public function test_a_note_is_no_problem_and_always_shows_the_reason(): void
    {
        [$code, $said] = $this->run_('server:health');
        $this->assertSame(1, $code, $said);

        $reason = 'done "elsewhere" for $5 \\ don\'t worry <fg=red>#1';
        foreach (['fails', 'warns'] as $check) {
            [$code, $said] = $this->excuse(['--server' => 'web', '--check' => $check, '--as' => 'note', '--reason' => $reason]);
            $this->assertSame(0, $code, $said);
        }
        $this->excuse(['--server' => 'web', '--check' => 'leaks', '--as' => 'warning', '--reason' => 'old copy']);
        $env = (string) file_get_contents("{$this->dir}/.env");
        $this->assertStringContainsString("\nOTHER=1\n", $env, 'the rest of .env stays');
        $this->load();   // what a new run reads from .env

        foreach ([[], ['--warn' => true]] as $options) {
            [$code, $said] = $this->run_('server:health', $options);
            $this->assertSame(0, $code, $said);
            $this->assertMatchesRegularExpression('/• fails\s+it broke/u', $said);
            $this->assertStringContainsString($reason, $said);
            $this->assertStringContainsString('a failure without this, since '.date('Y-m-d').', still true?', $said);
            $this->assertStringContainsString('a warning without this', $said);
            $this->assertStringNotContainsString('composer server mend', $said, 'an excused check asks for no repair');
            $this->assertStringContainsString('2 notes', $said);
            $this->assertMatchesRegularExpression('/! leaks/u', $said);
        }
        $this->assertStringContainsString('composer server mend', $this->run_('server:health', ['--details' => true])[1]);
        $this->assertStringContainsString('Note', $this->run_('server:health', ['--list' => true])[1]);
        $json = json_decode($this->run_('server:health', ['--json' => true])[1], true);
        $fails = array_column($json[0]['checks'], null, 'check')['fails'];
        $this->assertSame(['note', 'fail', $reason], [$fails['status'], $fails['was'], $fails['excuse']['reason']]);
    }

    public function test_a_warning_is_shown_as_one_with_the_repair_and_the_reason(): void
    {
        $this->excuse(['--server' => 'web', '--check' => 'fails', '--as' => 'warning', '--reason' => 'new site in March', '--until' => '2099-03-01']);
        $this->assertStringContainsString('SERVER_KIT_1_EXCUSE_FAILS="warning since '.date('Y-m-d').' until 2099-03-01: new site in March"', (string) file_get_contents("{$this->dir}/.env"));
        [, $said] = $this->run_('server:health', ['--check' => ['fails']]);
        $this->assertMatchesRegularExpression('/! fails\s+it broke/u', $said);
        $this->assertStringContainsString('composer server mend', $said);
        $this->assertStringContainsString('until 2099-03-01', $said);
    }

    public function test_no_reason_no_excuse(): void
    {
        $before = file_get_contents("{$this->dir}/.env");
        foreach ([null, '', '   ', '...', '-'] as $reason) {
            [$code, $said] = $this->excuse(['--server' => 'web', '--check' => 'fails', '--as' => 'note', '--reason' => $reason]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('No reason, no excuse', $said);
        }
        $this->assertSame($before, file_get_contents("{$this->dir}/.env"));

        foreach (['', 'note', 'note:', '"note:  .. "', 'note since 2026-12-26:'] as $line) {
            $this->load("SERVER_KIT_1_EXCUSE_FAILS={$this->quoted($line)}\n");
            [$code, $said] = $this->run_('server:health', ['--check' => ['fails']]);
            $this->assertSame(1, $code, $line);
            $this->assertMatchesRegularExpression('/✗ fails/u', $said);
            $this->assertStringContainsString('ignored, it has no reason', $said, $line);
        }
    }

    private function quoted(string $value): string
    {
        return '"'.trim($value, '"').'"';
    }

    public function test_after_its_last_day_the_failure_is_back_with_the_old_reason(): void
    {
        $line = 'note since 2026-12-26 until 2027-03-01: new site in March';
        $this->assertNull(Excuse::parse($line, '2027-03-01')->problem, 'the last day still counts');
        $this->assertSame('it ended on 2027-03-01', Excuse::parse($line, '2027-03-02')->problem);
        $this->load("SERVER_KIT_1_EXCUSE_FAILS=\"note until 2020-01-31: new site in March\"\n");
        [$code, $said] = $this->run_('server:health', ['--check' => ['fails']]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('ignored, it ended on 2020-01-31: new site in March', $said);
        $this->assertStringContainsString('composer server excuse --server=web --check=fails --as=note --reason="why"', $said);

        foreach (['2020-01-01', '2027-02-30', 'soon'] as $until) {
            $this->assertSame(1, $this->excuse(['--server' => 'web', '--check' => 'fails', '--as' => 'note', '--reason' => 'x y', '--until' => $until])[0], $until);
        }
        $this->assertSame('2027-02-30 is not a date', Excuse::parse('note until 2027-02-30: x', '2026-12-26')->problem);
    }

    public function test_every_value_is_a_named_option(): void
    {
        foreach ([
            [['words' => ['web', 'fails'], '--as' => 'note', '--reason' => 'why'], 'Say what each value is'],
            [['--check' => 'fails', '--as' => 'note', '--reason' => 'why'], 'Say which server with --server'],
            [['--server' => 'web', '--as' => 'note', '--reason' => 'why'], 'Say which check with --check'],
            [['--server' => 'web', '--check' => 'nope', '--as' => 'note', '--reason' => 'why'], 'has no check called nope'],
            [['--server' => 'web', '--check' => 'fails', '--reason' => 'why'], 'Say what it becomes with --as'],
            [['--server' => 'web', '--check' => 'leaks', '--as' => 'note', '--reason' => 'why'], 'leaks can only become a warning'],
        ] as [$options, $message]) {
            [$code, $said] = $this->excuse($options);
            $this->assertSame(1, $code);
            $this->assertStringContainsString($message, $said);
            $this->assertStringContainsString('composer server excuse --server=web --check=', $said);
        }
        $this->assertStringNotContainsString('EXCUSE', (string) file_get_contents("{$this->dir}/.env"));
    }

    public function test_normal_ends_it_and_a_check_that_passes_says_it_is_not_needed(): void
    {
        $before = file_get_contents("{$this->dir}/.env");
        $this->excuse(['--server' => 'web', '--check' => 'passes-now2', '--as' => 'note', '--reason' => 'why not']);
        $this->load();
        [$code, $said] = $this->run_('server:health', ['--check' => ['passes-now2']]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('not needed now, the check passes: why not', $said);
        $this->assertSame(0, $this->excuse(['--server' => 'web', '--check' => 'passes-now2', '--as' => 'normal'])[0]);
        $this->assertSame($before, file_get_contents("{$this->dir}/.env"), 'as it was');
    }

    public function test_a_misspelled_check_is_said_and_can_be_taken_out(): void
    {
        file_put_contents("{$this->dir}/.env", "SERVER_KIT_1_EXCUSE_FIALS=\"note: why\"\n", FILE_APPEND);
        $this->load();
        [, $said] = $this->run_('server:health');
        $this->assertStringContainsString('SERVER_KIT_n_EXCUSE_FIALS', $said);
        $this->assertSame(0, $this->excuse(['--server' => 'web', '--check' => 'fials', '--as' => 'normal'])[0]);
        $this->assertStringNotContainsString('FIALS', (string) file_get_contents("{$this->dir}/.env"));
    }

    public function test_a_note_on_leaks_written_by_hand_does_not_count(): void
    {
        $this->load("SERVER_KIT_1_EXCUSE_LEAKS=\"note: why\"\n");
        [$code, $said] = $this->run_('server:health', ['--check' => ['leaks']]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('ignored, leaks can only become a warning', $said);
        $this->assertStringContainsString('--as=warning', $said);
    }

    public function test_a_check_turned_off_in_the_config_is_a_note_that_asks_for_the_reason(): void
    {
        config(['server-kit.checks.skip' => ['fails']]);
        [, $said] = $this->run_('server:health');
        $this->assertMatchesRegularExpression('/• fails\s+not checked/u', $said);
        $this->assertStringContainsString('composer server excuse --server=web --check=fails --as=note', $said);
        $this->load("SERVER_KIT_1_EXCUSE_FAILS=\"note: no site here\"\n");
        $said = $this->run_('server:health')[1];
        $this->assertStringContainsString('no site here', $said);
        $this->assertStringNotContainsString('composer server excuse --server=web --check=fails --as=note', $said);
    }

    public function test_every_check_needs_a_name_of_its_own(): void
    {
        foreach (glob(dirname(__DIR__, 2).'/src/Health/Checks/*.php') as $file) {
            $class = 'PaulBonnette\\ServerKit\\Health\\Checks\\'.basename($file, '.php');
            if ($class !== \PaulBonnette\ServerKit\Health\Checks\Missing::class) {
                $names[] = $this->app->make($class)->name();
            }
        }
        $this->assertSame($names, array_values(array_unique($names)));
        $this->assertSame([], preg_grep('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $names, PREG_GREP_INVERT));

        // Checks a project adds: the wrong ones fail, and can't hide the one whose name they take.
        config(['server-kit.checks.add' => [ExcuseTwin::class, ExcuseNameless::class]]);
        $this->load("SERVER_KIT_1_EXCUSE_NAMES=\"note: why\"\n");
        [$code, $said] = $this->run_('server:health');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('ExcuseTwin has the same name as another check: fails', $said);
        $this->assertStringContainsString('ExcuseNameless has no name', $said);
        $this->assertMatchesRegularExpression('/✗ names/u', $said);
        $this->assertMatchesRegularExpression('/✗ fails\s+it broke/u', $said);
    }
}

abstract class ExcuseCheck extends Check
{
    public function category(): string { return 'web'; }

    public function command(Server $server): ?string { return null; }
}

class ExcuseFails extends ExcuseCheck
{
    public function name(): string { return 'fails'; }

    public function evaluate(Server $server, ?Output $output): Result { return Result::fail('it broke')->withHint('Run: composer server mend'); }
}

class ExcuseWarns extends ExcuseCheck
{
    public function name(): string { return 'warns'; }

    public function evaluate(Server $server, ?Output $output): Result { return Result::warn('it creaks')->withHint('Oil it.'); }
}

class ExcusePasses extends ExcuseCheck
{
    public function name(): string { return 'passes-now2'; }

    public function evaluate(Server $server, ?Output $output): Result { return Result::ok('fine'); }
}

class ExcuseLeaks extends ExcuseCheck
{
    public function name(): string { return 'leaks'; }

    public function evaluate(Server $server, ?Output $output): Result { return Result::fail('a leak'); }
}

class ExcuseTwin extends ExcusePasses
{
    public function name(): string { return 'fails'; }
}

class ExcuseNameless extends ExcusePasses
{
    public function name(): string { return ''; }
}
