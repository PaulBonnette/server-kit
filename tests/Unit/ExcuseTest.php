<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use PaulBonnette\ServerKit\Console\EnvFile;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Checks\Missing;
use PaulBonnette\ServerKit\Health\Excuse;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Helper\DescriptorHelper;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/** An admin may lower a check's failure, but only with a reason, and health keeps showing it. */
class ExcuseTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-excuse-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents("{$this->dir}/.env", "APP_NAME=x\n".EnvFile::NOTICE."\nSERVER_KIT_SSH_FROM=203.0.113.7\nSERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=admin\nSERVER_KIT_1_SOURCE=git@github.com:you/shop.git\n\nOTHER=1\n");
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
        $this->app->forgetInstance(ServerRepository::class);
        $code = Artisan::call($command, $options + ['--no-interaction' => true]);

        return [$code, Artisan::output()];
    }

    private function excuse(array $options): array
    {
        return $this->run_('server:excuse', $options);
    }

    public function test_an_excused_check_is_no_problem_and_always_shows_the_reason(): void
    {
        [$code, $said] = $this->run_('server:health');
        $this->assertSame(1, $code, $said);

        $month = LocalTime::now()->addMonthNoOverflow()->format('Y-m-d');
        $reason = 'done "elsewhere" for $5 \\ don\'t worry <fg=red>#1';
        foreach (['fails', 'warns'] as $check) {
            [$code, $said] = $this->excuse(['--check' => $check, '--reason' => $reason]);   // the rest by itself
            $this->assertSame(0, $code, $said);
            $this->assertStringContainsString("{$check} on web: excused until {$month}  (to remove it: composer server excuse --server=web --check={$check} --remove)", $said);
        }
        $this->excuse(['--server' => 'web', '--check' => 'leaked-secrets', '--reason' => 'old copy', '--until' => 'never']);
        $env = (string) file_get_contents("{$this->dir}/.env");
        $this->assertStringContainsString("\nOTHER=1\n", $env, 'the rest of .env stays');
        $today = LocalTime::date('Y-m-d');
        $this->assertStringContainsString("\nSERVER_KIT_1_EXCUSE_WARNS_SINCE={$today}\nSERVER_KIT_1_EXCUSE_WARNS_UNTIL={$month}\nSERVER_KIT_1_EXCUSE_LEAKED_SECRETS=\"old copy\"\nSERVER_KIT_1_EXCUSE_LEAKED_SECRETS_AS=warning\nSERVER_KIT_1_EXCUSE_LEAKED_SECRETS_SINCE={$today}\n", $env);
        $this->assertStringNotContainsString('EXCUSE_FAILS_AS', $env, 'only written for a warning');
        $this->load();   // what a new run reads from .env

        foreach ([[], ['--not-status' => ['ok']]] as $options) {
            [$code, $said] = $this->run_('server:health', $options);
            $this->assertSame(0, $code, $said);
            $this->assertStringContainsString("✓ fails           Excused: {$reason}  (until {$month})\n", $said);
            $this->assertStringNotContainsString('it broke', $said, 'what it found is in --details');
            $this->assertStringNotContainsString('without this, since', explode('leaked-secrets', $said)[0]);
            $this->assertStringNotContainsString('composer server mend', $said, 'an excused check asks for no repair');
            $this->assertStringContainsString('· 2 excused', $said);
            $this->assertMatchesRegularExpression('/! leaked-secrets/u', $said);
            $this->assertStringNotContainsString('--check=fails', $said, 'nothing left to excuse');
        }
        $details = $this->run_('server:health', ['--details' => true])[1];
        $this->assertStringContainsString('composer server mend', $details);
        $this->assertStringContainsString("✓ fails           Excused: {$reason}  (until {$month})\n", $details);
        $this->assertStringContainsString("→ Found         it broke  (a failure without this, since {$today})", $details);
        $this->assertMatchesRegularExpression('/Pass  Warn  Fail  Excused\n.*1     1           2\n/', $this->run_('server:health', ['--list' => true])[1]);
        $json = json_decode($this->run_('server:health', ['--json' => true])[1], true);
        $fails = array_column($json[0]['checks'], null, 'check')['fails'];
        $this->assertSame(['excused', 'fail', $reason], [$fails['status'], $fails['was'], $fails['excuse']['reason']]);
    }

    public function test_a_warning_is_shown_as_one_with_the_repair_and_the_reason(): void
    {
        $this->excuse(['--check' => 'fails', '--as' => 'warning', '--reason' => 'new site in March', '--until' => '2099-03-01']);
        $this->load();
        [, $said] = $this->run_('server:health', ['--check' => ['fails']]);
        $this->assertMatchesRegularExpression('/! fails\s+it broke/u', $said);
        $this->assertStringContainsString('composer server mend', $said);
        $this->assertStringContainsString('until 2099-03-01', $said);
        $this->assertMatchesRegularExpression('/→ Excused .*\n.*→ Fix .*\n.*→ Excuse  .*--check=fails\n/u', $said, 'to change it');

        // A new one replaces every line of the old one.
        $this->excuse(['--check' => 'fails', '--reason' => 'other', '--until' => 'forever']);
        $env = (string) file_get_contents("{$this->dir}/.env");
        $this->assertStringNotContainsString('EXCUSE_FAILS_AS', $env);
        $this->assertStringNotContainsString('EXCUSE_FAILS_UNTIL', $env);
        $this->assertSame(1, substr_count($env, 'EXCUSE_FAILS='));
        config(['server-kit.servers' => []]);
        $this->load();
        $this->assertStringContainsString("✓ fails           Excused: other  (forever)\n", $this->run_('server:health', ['--check' => ['fails']])[1]);
    }

    public function test_remove_takes_an_excuse_out(): void
    {
        $this->assertStringContainsString('Nothing is excused on web.', $this->excuse(['--remove' => true])[1]);
        $before = file_get_contents("{$this->dir}/.env");
        $this->excuse(['--check' => 'fails', '--reason' => 'done elsewhere', '--until' => '2099-03-01']);
        $this->excuse(['--check' => 'warns', '--reason' => 'later', '--until' => 'forever']);
        $this->load();

        // Which one: listed with their reasons, and 0 changes nothing.
        $env = file_get_contents("{$this->dir}/.env");
        [$code, $said] = $this->excuse(['--remove' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("Excused on web: fails, warns.\n    Example: composer server excuse --server=web --check=fails --remove", $said);
        $this->artisan('server:excuse', ['--remove' => true])
            ->expectsOutputToContain('[1] fails  done elsewhere  (until 2099-03-01)')
            ->expectsOutputToContain('[2] warns  later  (forever)')
            ->expectsQuestion('Choose', '0')->assertSuccessful();
        $this->assertSame($env, file_get_contents("{$this->dir}/.env"));
        $this->artisan('server:excuse', ['--remove' => true])->expectsQuestion('Choose', '2')
            ->expectsOutputToContain('✓ excuse removed: warns counts again')->assertSuccessful();
        $this->load();
        $this->assertStringContainsString('✓ excuse removed: fails counts again', $this->excuse(['--check' => 'fails', '--remove' => true])[1]);
        $this->assertSame($before, file_get_contents("{$this->dir}/.env"), 'nothing is left behind');

        // The old way says the new one, and a removal has no reason.
        $this->assertStringContainsString('composer server excuse --server=web --check=fails --remove', $this->excuse(['--check' => 'fails', '--as' => 'normal'])[1]);
        $this->assertSame(1, $this->excuse(['--check' => 'fails', '--remove' => true, '--reason' => 'x'])[0]);
        $this->assertSame($before, file_get_contents("{$this->dir}/.env"));
    }

    public function test_one_for_all_servers_is_not_said_to_be_gone(): void
    {
        $this->excuse(['--server' => 'all', '--check' => 'fails', '--reason' => 'for all']);
        $this->load();
        $this->assertStringContainsString('Nothing is excused on web alone. For all servers: fails', $this->excuse(['--server' => 'web', '--remove' => true])[1]);
        $this->excuse(['--server' => 'web', '--check' => 'fails', '--reason' => 'its own']);
        $this->load();
        $this->assertStringContainsString('excuse removed: fails now has the one for all servers', $this->excuse(['--server' => 'web', '--check' => 'fails', '--remove' => true])[1]);
    }

    public function test_the_help_starts_with_how_to_excuse_and_how_to_remove(): void
    {
        $out = new BufferedOutput;
        (new DescriptorHelper)->describe($out, $this->app->make(Kernel::class)->all()['server:excuse']);
        $said = $out->fetch();
        $this->assertStringContainsString("Usage:\n  Excuse a check       composer server excuse --server=NAME --check=CHECK\n", $said);
        $this->assertStringContainsString("\n  Remove an excuse     composer server excuse --server=NAME --check=CHECK --remove\n", $said);
        $this->assertStringNotContainsString('normal', explode('--help', $said)[0]);
    }

    public function test_in_a_terminal_it_asks_which_check_and_why(): void
    {
        $this->artisan('server:excuse')
            ->expectsQuestion('Which check (not passing now: fails, leaked-secrets, warns)', 'fails')
            ->expectsQuestion('Why excused', 'done elsewhere')
            ->expectsQuestion('Until what date (YYYY-MM-DD) or forever', 'tomorrow')
            ->expectsQuestion('Until what date (YYYY-MM-DD) or forever', '2020-01-01')
            ->expectsQuestion('Until what date (YYYY-MM-DD) or forever', 'Forever')
            ->expectsOutputToContain('fails on web: excused forever')->assertSuccessful();
        $env = (string) file_get_contents("{$this->dir}/.env");
        $this->assertStringContainsString('EXCUSE_FAILS="done elsewhere"', $env);
        $this->assertStringNotContainsString('EXCUSE_FAILS_UNTIL', $env);
        $this->artisan('server:excuse', ['--check' => 'warns'])
            ->expectsQuestion('Why excused', '')
            ->expectsOutputToContain('No reason, no excuse')->assertFailed();
        $this->assertStringNotContainsString('WARNS', (string) file_get_contents("{$this->dir}/.env"));

        // More than one server: which.
        file_put_contents("{$this->dir}/.env", "SERVER_KIT_2_ALIAS=shop\nSERVER_KIT_2_TYPE=laravel-caddy\nSERVER_KIT_2_HOST=203.0.113.10\nSERVER_KIT_2_USER=admin\nSERVER_KIT_2_SOURCE=git@github.com:you/shop.git\n", FILE_APPEND);
        $this->load();
        $this->app->forgetInstance(ServerRepository::class);
        $this->artisan('server:excuse', ['--check' => 'warns', '--reason' => 'why not'])
            ->expectsQuestion('Which server (web, shop, or all)', 'shop')->assertSuccessful();
        $this->assertStringContainsString('SERVER_KIT_2_EXCUSE_WARNS="why not"', (string) file_get_contents("{$this->dir}/.env"));
        $this->assertStringContainsString('Say which server with --server', $this->excuse(['--check' => 'warns', '--reason' => 'x'])[1]);
    }

    public function test_excused_has_a_colour_of_its_own_from_one_place(): void
    {
        $this->assertSame('magenta', Status::Excused->color());
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! str_ends_with((string) $file, 'Status.php')) {
                $this->assertStringNotContainsString('magenta', (string) file_get_contents((string) $file), "{$file}: use Status::Excused->color(), and only for excuses");
            }
        }
        $this->excuse(['--check' => 'fails', '--reason' => 'why']);
        $this->load();
        $this->app->forgetInstance(ServerRepository::class);
        $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        Artisan::call('server:health', ['--check' => ['fails']], $out);
        $said = $out->fetch();
        foreach (['✓', 'Excused', '1 excused'] as $part) {
            $this->assertStringContainsString("\e[35m{$part}\e[39m", $said);
        }
    }

    public function test_no_reason_no_excuse(): void
    {
        $before = file_get_contents("{$this->dir}/.env");
        foreach ([null, '', '   ', '...', '-'] as $reason) {
            [$code, $said] = $this->excuse(['--check' => 'fails', '--reason' => $reason]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('No reason, no excuse', $said);
        }
        $this->assertSame($before, file_get_contents("{$this->dir}/.env"));
    }

    public function test_an_excuse_that_is_not_in_order_is_ignored_and_says_which_line(): void
    {
        foreach ([
            'SERVER_KIT_1_EXCUSE_FAILS=' => 'the reason is missing  (SERVER_KIT_1_EXCUSE_FAILS in .env)',
            'SERVER_KIT_1_EXCUSE_FAILS=" .. "' => 'the reason is missing  (SERVER_KIT_1_EXCUSE_FAILS in .env)',
            'SERVER_KIT_1_EXCUSE_FAILS_AS=warning' => 'the reason is missing  (SERVER_KIT_1_EXCUSE_FAILS in .env)',
            "SERVER_KIT_1_EXCUSE_FAILS=why\nSERVER_KIT_1_EXCUSE_FAILS_AS=note" => 'say excused or warning  (SERVER_KIT_1_EXCUSE_FAILS_AS in .env)',
            "SERVER_KIT_1_EXCUSE_FAILS=why\nSERVER_KIT_1_EXCUSE_FAILS_UNTIL=2027-02-30" => '2027-02-30 is not a date  (SERVER_KIT_1_EXCUSE_FAILS_UNTIL in .env)',
            "SERVER_KIT_1_EXCUSE_LEAKED_SECRETS=why\nSERVER_KIT_1_EXCUSE_LEAKED_SECRETS_AS=excused" => 'leaked-secrets can only become a warning  (SERVER_KIT_1_EXCUSE_LEAKED_SECRETS_AS in .env)',
        ] as $lines => $message) {
            $this->load("{$lines}\n");
            [$code, $said] = $this->run_('server:health', ['--check' => ['fails', 'leaked-secrets']]);
            $this->assertSame(1, $code, $lines);
            $this->assertStringContainsString("→ Excused       ignored: {$message}", $said);
            $this->assertStringNotContainsString('Renew', $said);
            $this->assertMatchesRegularExpression('/✗ fails/u', $said);
        }
    }

    public function test_after_its_last_day_the_failure_is_back_with_the_old_reason(): void
    {
        $env = ['reason' => 'new site in March', 'until' => '2027-03-01'];
        $this->assertNull(Excuse::from($env, 'x', '2027-03-01')->problem, 'the last day still counts');
        $this->assertTrue(Excuse::from($env, 'x', '2027-03-02')->ended);
        foreach (['forever', 'Never', ''] as $noEnd) {   // typed in .env by hand, too
            $excuse = Excuse::from(['until' => $noEnd] + $env, 'x', '2099-01-01');
            $this->assertSame([null, null], [$excuse->problem, $excuse->until], $noEnd);
        }
        $this->load("SERVER_KIT_1_EXCUSE_FAILS=\"new site in March\"\nSERVER_KIT_1_EXCUSE_FAILS_AS=warning\nSERVER_KIT_1_EXCUSE_FAILS_UNTIL=2020-01-31\n");
        [$code, $said] = $this->run_('server:health', ['--check' => ['fails']]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('→ Excused       until 2020-01-31, so not any more: new site in March', $said);
        $this->assertStringContainsString('→ Excuse        composer server excuse --server=web --check=fails', $said);

        foreach (['2020-01-01', '2027-02-30', 'soon'] as $until) {
            $this->assertSame(1, $this->excuse(['--check' => 'fails', '--reason' => 'x y', '--until' => $until])[0], $until);
        }
    }

    public function test_what_it_cannot_use_is_refused_with_an_example(): void
    {
        foreach ([
            [['words' => ['web', 'fails'], '--reason' => 'why'], 'Say what each value is'],
            [['--server' => 'nope', '--check' => 'fails', '--reason' => 'why'], 'No server is called nope'],
            [['--reason' => 'why'], 'Say which check with --check'],
            [['--check' => 'nope', '--reason' => 'why'], 'has no check called nope'],
            [['--check' => 'fails', '--as' => 'note', '--reason' => 'why'], "--as=note isn't one of these"],
            [['--check' => 'leaked-secrets', '--as' => 'excused', '--reason' => 'why'], 'leaked-secrets can only become a warning'],
        ] as [$options, $message]) {
            [$code, $said] = $this->excuse($options);
            $this->assertSame(1, $code);
            $this->assertStringContainsString($message, $said);
            $this->assertMatchesRegularExpression('/Example: composer server excuse --server=\w+ --check=[a-z-]+ --reason="/', $said);
        }
        $this->assertStringNotContainsString('EXCUSE', (string) file_get_contents("{$this->dir}/.env"));
    }

    public function test_normal_ends_it_and_a_check_that_passes_says_it_is_not_needed(): void
    {
        $before = file_get_contents("{$this->dir}/.env");
        $this->excuse(['--check' => 'passes-now2', '--as' => 'warning', '--reason' => 'why not']);
        $this->load();
        [$code, $said] = $this->run_('server:health', ['--check' => ['passes-now2']]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('→ Excused       not needed now: why not', $said);
        $this->assertSame(0, $this->excuse(['--check' => 'passes-now2', '--remove' => true])[0]);
        $this->assertSame($before, file_get_contents("{$this->dir}/.env"), 'as it was');
    }

    public function test_one_excuse_for_every_server_and_a_servers_own_comes_first(): void
    {
        file_put_contents("{$this->dir}/.env", "SERVER_KIT_2_ALIAS=shop\nSERVER_KIT_2_TYPE=laravel-caddy\nSERVER_KIT_2_HOST=203.0.113.10\nSERVER_KIT_2_USER=admin\nSERVER_KIT_2_SOURCE=git@github.com:you/shop.git\n", FILE_APPEND);
        $before = file_get_contents("{$this->dir}/.env");
        $this->load();
        [$code, $said] = $this->excuse(['--server' => 'all', '--check' => 'fails', '--reason' => 'new sites in March', '--as' => 'warning', '--until' => '2099-03-01']);
        $this->assertSame(0, $code, $said);
        $this->assertStringContainsString('✓ only a warning until 2099-03-01  (to remove it: add --remove)', $said);
        $this->excuse(['--server' => 'all', '--check' => 'passes-now2', '--reason' => 'why not']);
        $today = LocalTime::date('Y-m-d');
        $env = (string) file_get_contents("{$this->dir}/.env");
        $this->assertStringContainsString("SERVER_KIT_SSH_FROM=203.0.113.7\nSERVER_KIT_ALL_EXCUSE_FAILS=\"new sites in March\"\nSERVER_KIT_ALL_EXCUSE_FAILS_AS=warning\nSERVER_KIT_ALL_EXCUSE_FAILS_SINCE={$today}\nSERVER_KIT_ALL_EXCUSE_FAILS_UNTIL=2099-03-01\nSERVER_KIT_ALL_EXCUSE_PASSES_NOW2=\"why not\"\n", $env);

        $this->excuse(['--server' => 'shop', '--check' => 'fails', '--reason' => 'shop only']);
        config(['server-kit.servers' => []]);
        $this->load();
        $servers = ServerList::fromEnv(Dotenv::parse((string) file_get_contents("{$this->dir}/.env")));
        $this->assertSame(['new sites in March', 'shop only'], [$servers['web']['excuses']['fails']['reason'], $servers['shop']['excuses']['fails']['reason']]);
        $this->assertArrayNotHasKey('as', $servers['shop']['excuses']['fails'], 'its own excuse is not mixed with the one for all');

        [, $said] = $this->run_('server:health', ['--check' => ['fails', 'passes-now2']]);
        $this->assertStringContainsString("→ Excused       new sites in March  (for all servers, a failure without this, since {$today}, until 2099-03-01, still true?)", $said);
        $this->assertStringContainsString('✓ fails           Excused: shop only  (until ', $said);
        $this->assertStringNotContainsString('not needed now', $said, 'another server may need the one for all');

        $this->load("SERVER_KIT_ALL_EXCUSE_WARNS=every\n");
        $this->assertStringContainsString('✓ warns           Excused: every  (all servers, forever)', $this->run_('server:health', ['--check' => ['warns']])[1]);

        // Not for one server: it says how.
        [$code, $said] = $this->excuse(['--server' => 'web', '--check' => 'fails', '--remove' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('composer server excuse --server=all --check=fails --remove', $said);
        $this->excuse(['--server' => 'shop', '--check' => 'fails', '--remove' => true]);
        $this->excuse(['--server' => 'all', '--check' => 'passes-now2', '--remove' => true]);
        $this->assertSame(0, $this->excuse(['--server' => 'all', '--check' => 'fails', '--remove' => true])[0]);
        $this->assertSame($before, file_get_contents("{$this->dir}/.env"), 'as it was');

        $this->load("SERVER_KIT_ALL_EXCUSE_FAILS=\"old\"\nSERVER_KIT_ALL_EXCUSE_FAILS_UNTIL=2020-01-31\n");
        $this->assertStringContainsString('→ Excuse        composer server excuse --server=all --check=fails', $this->run_('server:health', ['--check' => ['fails']])[1]);
        $this->load("SERVER_KIT_ALL_EXCUSE_FAILS_AS=warning\n");
        $this->assertStringContainsString('ignored: the reason is missing  (SERVER_KIT_ALL_EXCUSE_FAILS in .env)', $this->run_('server:health', ['--check' => ['fails']])[1]);
    }

    /** A check that never ran must not look like one that passed. */
    public function test_health_refuses_a_check_it_does_not_have(): void
    {
        foreach ([
            [['--check' => ['leaks']], 'There is no check called leaks. The checks: fails, leaked-secrets, passes-now2, warns.'],
            [['--check' => ['passes-now2,fials']], 'There is no check called fials.'],
            [['--check' => ['leaks'], '--json' => true], 'There is no check called leaks.'],
            [['--group' => ['nothing']], 'There is no group called nothing. The groups: '],
            [['--group' => ['software']], 'No checks of the group software run on web.'],
            [['--category' => ['patches', 'web']], '--category is now --group: --group=updates,website.'],
            [['--category' => ['nothing']], '--category is now --group, with the names health shows: system, updates, '],
            [['--check' => ['away']], "The check away doesn't run on web."],
        ] as [$options, $message]) {
            config(['server-kit.checks.add' => [ExcuseAway::class]]);
            [$code, $said] = $this->run_('server:health', $options);
            $this->assertSame(1, $code, $message);
            $this->assertStringContainsString($message, $said);
            $this->assertStringNotContainsString(' passed', $said);
        }
        [$code, $said] = $this->run_('server:health', ['--check' => ['passes-now2']]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('1 check passed', $said);
    }

    public function test_no_setting_skips_a_check(): void
    {
        config(['server-kit.checks.skip' => ['fails']]);
        $this->assertMatchesRegularExpression('/✗ fails\s+it broke/u', $this->run_('server:health')[1]);
    }

    public function test_every_check_needs_a_name_of_its_own(): void
    {
        foreach (glob(dirname(__DIR__, 2).'/src/Health/Checks/*.php') as $file) {
            $class = 'PaulBonnette\\ServerKit\\Health\\Checks\\'.basename($file, '.php');
            if ($class !== Missing::class) {
                $names[] = $this->app->make($class)->name();
            }
        }
        $this->assertSame($names, array_values(array_unique($names)));
        $this->assertSame([], preg_grep('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $names, PREG_GREP_INVERT));
        $this->assertSame([], preg_grep('/(^|-)(as|since|until)$/D', $names));

        // Checks a project adds: the wrong ones fail, and can't hide the one whose name they take.
        config(['server-kit.checks.add' => [ExcuseTwin::class, ExcuseNameless::class, ExcuseUntil::class]]);
        $this->load("SERVER_KIT_1_EXCUSE_NAMES=why\n");
        [$code, $said] = $this->run_('server:health');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('ExcuseTwin has the same name as another check: fails', $said);
        $this->assertStringContainsString('ExcuseNameless has no name', $said);
        $this->assertStringContainsString('ends like a line of an excuse', $said);
        $this->assertMatchesRegularExpression('/✗ names/u', $said);
        $this->assertMatchesRegularExpression('/✗ fails\s+it broke/u', $said);
    }
}

abstract class ExcuseCheck extends Check
{
    public function category(): string
    {
        return 'web';
    }

    public function command(Server $server): ?string
    {
        return null;
    }
}

class ExcuseFails extends ExcuseCheck
{
    public function name(): string
    {
        return 'fails';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        return Result::fail('it broke')->withHint('Run: composer server mend');
    }
}

class ExcuseWarns extends ExcuseCheck
{
    public function name(): string
    {
        return 'warns';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        return Result::warn('it creaks')->withHint('Oil it.');
    }
}

class ExcusePasses extends ExcuseCheck
{
    public function name(): string
    {
        return 'passes-now2';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        return Result::ok('fine');
    }
}

class ExcuseLeaks extends ExcuseCheck
{
    public function name(): string
    {
        return 'leaked-secrets';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        return Result::fail('a leak');
    }
}

class ExcuseTwin extends ExcusePasses
{
    public function name(): string
    {
        return 'fails';
    }
}

class ExcuseNameless extends ExcusePasses
{
    public function name(): string
    {
        return '';
    }
}

class ExcuseUntil extends ExcusePasses
{
    public function name(): string
    {
        return 'open-until';
    }
}

class ExcuseAway extends ExcusePasses
{
    public function name(): string
    {
        return 'away';
    }

    public function applies(Server $server): bool
    {
        return false;
    }
}
