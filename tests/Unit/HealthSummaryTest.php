<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use PaulBonnette\ServerKit\Console\AuditCommand;
use PaulBonnette\ServerKit\Console\HealthCommand;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Ssh\SshError;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

class HealthSummaryTest extends TestCase
{
    private function said(array $reports, array $options = []): string
    {
        $command = new HealthCommand;
        $command->setInput(new ArrayInput($options, new InputDefinition([new InputOption('status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('not-status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY)])));

        return strip_tags((string) (new \ReflectionMethod($command, 'lastLine'))->invoke($command, $reports));
    }

    private function report(array $results, bool $reachable = true): ServerReport
    {
        return new ServerReport($this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']), $reachable, null, $results);
    }

    public function test_the_last_line_counts_and_points_at_the_advice(): void
    {
        $says = $this->said(['web' => $this->report(['a' => Result::fail('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')])]);
        $this->assertSame('✗ 1 failure. 2 warnings.  → Follow the advice above  (--status=warn,fail shows only these)', $says);

        $this->assertSame('! 3 warnings.  → Follow the advice above  (--status=warn,fail shows only these)', $this->said(['web' => $this->report(['a' => Result::warn('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')])]));
        $this->assertSame('! 1 warning.  → Follow the advice above  (--status=warn,fail shows only this)', $this->said(['web' => $this->report(['a' => Result::warn('x')])]));
        $this->assertSame('✗ 2 failures.  → Follow the advice above  (--status=warn,fail shows only these)', $this->said(['web' => $this->report(['a' => Result::fail('x'), 'b' => Result::fail('y')])]));
        $this->assertSame('✗ 1 failure.', $this->said(['web' => $this->report([], reachable: false)]), 'a server that does not answer');

        // More than one server: how many of them.
        $this->assertSame('✗ 1 check passed on 2 servers. 1 server with failures. 2 warnings on 1 server.  → Follow the advice above  (--status=warn,fail shows only these)', $this->said([
            'web' => $this->report(['a' => Result::fail('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')]),
            'shop' => $this->report(['a' => Result::ok('fine')]),
        ]));
    }

    public function test_the_last_line_says_how_many_checks_passed(): void
    {
        [$ok, $excused] = [Result::ok('fine'), new Result(Status::Excused, 'x')];
        $this->assertSame('✓ 2 checks passed. No failures. No warnings.', $this->said(['web' => $this->report(['a' => $ok, 'b' => $ok, 'c' => Result::skip('x')])]), 'a skipped one did not pass');
        $this->assertSame('✓ 1 check passed. 1 excused. No failures. No warnings.', $this->said(['web' => $this->report(['a' => $ok, 'b' => $excused])], ['--status' => ['warn,fail']]));
        $this->assertSame('✓ 2 system checks passed. No failures. No warnings.', $this->said(['web' => $this->report(['a' => $ok, 'b' => $ok])], ['--group' => ['system']]));
        $this->assertSame('✓ 2 checks passed. No failures. No warnings.', $this->said(['web' => $this->report(['a' => $ok, 'b' => $ok])], ['--group' => ['system,app']]));
        $this->assertSame('! 1 check passed. 1 excused. 1 warning.  → Follow the advice above  (--status=warn,fail shows only this)', $this->said(['web' => $this->report(['a' => $ok, 'b' => $excused, 'c' => Result::warn('x')])]));

        $web = $this->report(['a' => $ok, 'b' => $ok]);
        $this->assertSame('✓ 4 checks passed on 2 servers. No failures. No warnings.', $this->said(['web' => $web, 'shop' => $web]));
        $this->assertSame('✗ 2 checks passed on 1 server. 1 server with failures.', $this->said(['web' => $web, 'pi' => $this->report([], reachable: false)]), 'one that does not answer');
    }

    public function test_the_last_line_ends_with_the_time_and_the_date(): void
    {
        $when = '7.5s. '.LocalTime::now()->format('M j, Y');
        $ends = function (array $reports, array $options = []): string {
            $lines = explode("\n", trim($this->rendered($reports, $options, 7.51)));

            return end($lines);
        };
        $web = ['web' => $this->report(['a' => Result::ok('x'), 'b' => Result::warn('y')])];
        $this->assertSame("✓ 1 check passed. No failures. No warnings. {$when}", $ends(['web' => $this->report(['a' => Result::ok('x')])]));
        $this->assertSame("! 1 check passed. 1 warning. {$when}  → Follow the advice above  (--status=warn,fail shows only this)", $ends($web), 'the advice stays last');
        $this->assertSame("! 1 check passed. 1 warning. {$when}  → Follow the advice above", $ends($web, ['--status' => ['warn,fail']]));
        $this->assertSame("✗ 1 failure. {$when}", $ends(['web' => new ServerReport($this->server([]), false, 'no answer')]));
    }

    public function test_a_report_names_the_server_and_its_site_with_a_port_that_is_not_80_or_443(): void
    {
        foreach ([
            'example.com' => 'example.com',
            'https://example.com' => 'example.com',
            'http://example.com' => 'example.com',
            'https://example.com:443' => 'example.com',
            'https://example.com:4443' => 'example.com:4443',
            'example.com:4443' => 'example.com:4443',
        ] as $url => $statusn) {
            $this->assertSame("\"web\" {$statusn}", $this->subject(['url' => $url]), $url);
        }
        $this->assertSame('"web"', $this->subject([]), 'no site: only the name');
    }

    public function test_the_verdict_before_the_name(): void
    {
        $verdict = fn (ServerReport $report, HealthCommand $command = new HealthCommand) => (new \ReflectionMethod(HealthCommand::class, 'verdict'))->invoke($command, $report);

        $this->assertSame('Healthy Server', $verdict($this->report(['a' => Result::ok('x')])));
        $this->assertSame('Server with warnings', $verdict($this->report(['a' => Result::warn('x')])));
        $this->assertSame('Unhealthy Server', $verdict($this->report(['a' => Result::warn('x'), 'b' => Result::fail('x')])));
        $this->assertSame('Unreachable Server', $verdict($this->report([], reachable: false)));
        $this->assertSame('Security of Server', $verdict($this->report(['a' => Result::ok('x')]), new AuditCommand));
    }

    private function subject(array $entry): string
    {
        return (new \ReflectionMethod(HealthCommand::class, 'subject'))->invoke(null, $this->server($entry + ['source' => 'git@github.com:you/shop.git']));
    }

    public function test_a_server_that_does_not_answer_says_what_may_be_the_case(): void
    {
        $status = function (array $said): array {
            $reports = [];
            foreach ($said as $name => [$host, $stderr]) {
                $server = new Server($name, $host, 'admin');
                $reports[$name] = new ServerReport($server, false, SshError::explain($server, $stderr), ssh: SshError::read($server, $stderr));
            }
            $command = new HealthCommand;
            $out = new BufferedOutput;
            $command->setLaravel($this->app);
            $command->setOutput(new OutputStyle(new ArrayInput([]), $out));
            $command->setInput(new ArrayInput([], new InputDefinition([new InputOption('status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('not-status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('details'), new InputOption('list'), new InputOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY)])));
            (new \ReflectionMethod($command, 'render'))->invoke($command, $reports, 0.1);

            return explode("\n", trim($out->fetch()));
        };

        $this->assertSame([
            '✗ Unreachable Server "pi" · admin@192.168.1.136',
            '  access',
            '            ✗ connect         No route to host (port 22)',
            "              ? Switched off  check that it's on, and on your network",
            '              ? New address   composer server edit pi --host=NEW-ADDRESS',
            '              ? Locked out    https://github.com/PaulBonnette/server-kit#if-you-are-locked-out',
            '',
            '✗ Unreachable Server "test" · admin@203.0.113.9',
            '  access',
            "            ✗ connect         the server's SSH host key changed",
            '              ? Rebuilt it    composer server edit test --forget-key --user=root',
            "              ? Not rebuilt   don't connect: another machine may be answering",
            '',
            '✗ 2 servers with failures. 0.1s. '.LocalTime::now()->format('M j, Y'),
        ], $status([
            'pi' => ['192.168.1.136', 'ssh: connect to host 192.168.1.136 port 22: No route to host'],
            'test' => ['203.0.113.9', 'Host key verification failed.'],
        ]));
        $refused = $status(['web' => ['203.0.113.9', 'admin@203.0.113.9: Permission denied (publickey).']]);
        $this->assertContains('              ? New cloud server   composer server edit web --user=root  (it logs in as root at first)', $refused);
        $this->assertSame('✗ 1 failure. 0.1s. '.LocalTime::now()->format('M j, Y'), end($refused));
    }

    public function test_one_group_says_so_at_the_top(): void
    {
        $status = function (string $group): string {
            $command = new HealthCommand;
            $command->setLaravel($this->app);
            $command->setOutput(new OutputStyle(new ArrayInput([]), $out = new BufferedOutput));
            $command->setInput(new ArrayInput(['--group' => [$group]], new InputDefinition([new InputOption('status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('not-status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('details'), new InputOption('list'), new InputOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY)])));
            $report = new ServerReport($this->server([]), true, null, ['x' => Result::ok('x')], [], 0.1, ['x' => explode(',', $group)[0]]);
            (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report], 0.1);

            return $out->fetch();
        };
        $this->assertMatchesRegularExpression('/^✓ Healthy Server .* · website only · 1 ok$/mu', $status('website'));
        $this->assertStringNotContainsString('alias', $status('website'), 'a line of system');
        $this->assertStringContainsString(' · system, website only · 1 ok', $status('website,system'));
        $this->assertStringContainsString('alias', $status('system'));
    }

    public function test_a_group_is_named_once(): void
    {
        $groups = function (array $results, array $groups, array $options = []): array {
            $command = new HealthCommand;
            $out = new BufferedOutput;
            $command->setLaravel($this->app);
            $command->setOutput(new OutputStyle(new ArrayInput([]), $out));
            $command->setInput(new ArrayInput($options, new InputDefinition([new InputOption('status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('not-status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('details'), new InputOption('list'), new InputOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY)])));
            $report = new ServerReport($this->server([]), true, null, $results, [], 0.1, $groups);
            (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report], 0.1);
            preg_match_all('/^  ([a-z]+)$/m', $out->fetch(), $m);

            return $m[1];
        };
        $ok = Result::ok('x');
        $this->assertSame(['system', 'app'], $groups(['os' => $ok, 'env' => $ok], ['os' => 'system', 'env' => 'app']));
        $this->assertSame(['check', 'system', 'app'], $groups(['names' => Result::fail('x'), 'os' => $ok, 'disk' => $ok, 'env' => $ok], ['names' => 'check', 'os' => 'system', 'disk' => 'system', 'env' => 'app']));
        $this->assertSame(['check', 'system'], $groups(['names' => Result::fail('x')], ['names' => 'check']));
        $this->assertSame(['app'], $groups(['os' => $ok, 'env' => Result::warn('x')], ['os' => 'system', 'env' => 'app'], ['--status' => ['warn,fail']]));
    }

    /** Under every Fix, last, with nothing to fill in. */
    public function test_every_fix_has_an_excuse_below_it(): void
    {
        $status = function (string $check, Result $result): array {
            $command = new HealthCommand;
            $command->setLaravel($this->app);
            $command->setOutput(new OutputStyle(new ArrayInput([]), $out = new BufferedOutput));
            $command->setInput(new ArrayInput([], new InputDefinition([new InputOption('status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('not-status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('details'), new InputOption('list'), new InputOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY)])));
            (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => new ServerReport($this->server(), true, null, [$check => $result])], 0.1);
            preg_match_all('/^ {14}→ (.+?) *$/mu', $out->fetch(), $m);

            return array_map(fn ($line) => (string) preg_replace('/  +/', ' ', $line), $m[1]);
        };
        $fix = 'Fix composer server mend';
        $excuse = 'Excuse composer server excuse --server=web --check=';
        $hint = 'Run: composer server mend';
        foreach (['a', 'leaked-secrets', 'dns', 'sitemap-job'] as $check) {
            $this->assertSame([$fix, $excuse.$check], $status($check, Result::warn('x')->withHint($hint)));
            $this->assertSame([$fix, $excuse.$check], $status($check, Result::fail('x')->withHint($hint)));
        }
        $this->assertSame([$excuse.'a'], $status('a', Result::fail('x')), 'a check of their own without advice');

        $this->assertSame([], $status('a', Result::ok('x')->withHint($hint)));
        $this->assertSame([], $status('a', Result::skip('x')->withHint($hint)), 'skipped is no problem: no Fix either');
        $this->assertSame([$fix], $status('names', Result::fail('x')->withHint($hint)), 'only the code can put that right');
        $own = 'composer server excuse --server=web --check=a';
        $this->assertSame(["Excuse {$own} (it is meant to be so)"], $status('a', Result::fail('x')->withHint("It is meant to be so: {$own}")), 'said once');
    }

    /** What health prints for these reports, without colours. */
    private function rendered(array $reports, array $options, float $seconds = 0.1): string
    {
        $many = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
        $command = new HealthCommand;
        $command->setLaravel($this->app);
        $command->setOutput(new OutputStyle(new ArrayInput([]), $out = new BufferedOutput));
        $command->setInput(new ArrayInput($options, new InputDefinition([new InputOption('details'), new InputOption('list'), new InputOption('group', null, $many), new InputOption('status', null, $many), new InputOption('not-status', null, $many)])));
        (new \ReflectionMethod($command, 'render'))->invoke($command, $reports, $seconds);

        return $out->fetch();
    }

    private function oneOfEach(): ServerReport
    {
        return $this->report(['good' => Result::ok('x'), 'meh' => Result::warn('x'), 'bad' => Result::fail('x'), 'left' => Result::skip('x'), 'known' => new Result(Status::Excused, 'x')]);
    }

    public function test_status_shows_only_checks_with_these_results(): void
    {
        foreach ([
            'ok' => ['good'],
            'warn' => ['meh'],
            'fail' => ['bad'],
            'skip' => ['left'],
            'excused' => ['known'],
            'warn,fail' => ['meh', 'bad'],
            '!ok' => ['meh', 'bad', 'left', 'known'],
            '!ok,skip' => ['meh', 'bad', 'known'],
            '!skip' => ['good', 'meh', 'bad', 'known'],
        ] as $status => $names) {
            $option = str_starts_with($status, '!') ? '--not-status' : '--status';
            $out = $this->rendered(['web' => $this->oneOfEach()], [$option => [ltrim($status, '!')]]);
            preg_match_all('/^ {12}\S (\S+)/mu', $out, $m);
            $this->assertSame($names, $m[1], $status);
            $this->assertStringContainsString('1 ok · 1 warning · 1 failed · 1 excused · 1 skipped', $out, 'the summary counts all of them');
        }
        $this->assertStringContainsString('No check to show for --status=skip', $this->rendered(['web' => $this->report(['a' => Result::ok('x')])], ['--status' => ['skip']]));
    }

    public function test_the_last_line_says_which_problems_status_left_out(): void
    {
        $web = ['web' => $this->report(['a' => Result::fail('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')])];
        $this->assertSame('✗ 1 failure. 2 warnings.  → Follow the advice above', $this->said($web, ['--status' => ['warn,fail']]));
        $this->assertSame('✗ 1 failure. 2 warnings.  → Follow the advice above  (1 is hidden: --status=warn,fail shows it)', $this->said($web, ['--status' => ['warn']]));
        $this->assertSame('✗ 1 failure. 2 warnings.  → Follow the advice above  (2 are hidden: --status=warn,fail shows them)', $this->said($web, ['--status' => ['fail']]));
        $this->assertSame('✗ 1 failure. 2 warnings.  (3 are hidden: --status=warn,fail shows them)', $this->said($web, ['--status' => ['skip']]), 'no advice above');
        $this->assertSame('✗ 1 failure. 2 warnings.  → Follow the advice above  (1 is hidden: --status=warn,fail shows it)', $this->said($web, ['--not-status' => ['fail']]));
    }

    public function test_the_list_shows_only_servers_with_these_results(): void
    {
        $reports = [
            'one' => new ServerReport($this->server(['url' => 'one.example.com']), true, null, ['a' => Result::ok('x'), 'b' => Result::skip('x')]),
            'two' => new ServerReport($this->server(['url' => 'two.example.com']), true, null, ['a' => Result::warn('x')]),
            'three' => new ServerReport($this->server(['url' => 'three.example.com']), true, null, ['a' => new Result(Status::Excused, 'x'), 'b' => Result::ok('x')]),
            'gone' => new ServerReport($this->server(['url' => 'gone.example.com']), false, 'no answer'),
        ];
        $listed = function (array $options) use ($reports): array {
            preg_match_all('/^web +(one|two|three|gone)\.example/m', $this->rendered($reports, ['--list' => true] + $options), $m);

            return $m[1];
        };
        $this->assertSame(['one', 'two', 'three', 'gone'], $listed([]));
        $this->assertSame(['two', 'gone'], $listed(['--status' => ['warn,fail']]));
        $this->assertSame(['one', 'gone'], $listed(['--status' => ['skip']]));
        $this->assertSame(['one', 'two', 'three', 'gone'], $listed(['--not-status' => ['ok']]));

        $this->assertStringNotContainsString('Skipped', $this->rendered($reports, ['--list' => true]));
        $out = $this->rendered($reports, ['--list' => true, '--status' => ['skip']]);
        $this->assertMatchesRegularExpression('/Pass  Warn  Fail  Excused  Skipped$/m', $out);
        $this->assertMatchesRegularExpression('/^web +one\.example.* 1 {26}1$/m', $out, 'under its heading');
        $this->assertStringContainsString('No server to show for --status=skip', $this->rendered(['two' => $reports['two']], ['--list' => true, '--status' => ['skip']]));
    }

    public function test_a_healthy_report_and_status(): void
    {
        $this->assertSame('✗ 1 failure.  → Follow the advice above', $this->said(['web' => $this->report(['a' => Result::fail('x')])], ['--status' => ['warn,fail']]));
        $this->assertSame('✓ 1 check passed. No failures. No warnings.', $this->said(['web' => $this->report(['a' => Result::ok('fine')])]));
    }

    public function test_a_problem_shows_its_fix_as_an_arrow_row_under_the_check_name(): void
    {
        $out = new BufferedOutput;
        $command = new HealthCommand;
        $command->setOutput(new OutputStyle(new ArrayInput([]), $out));
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput([], new InputDefinition([
            new InputOption('status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('not-status', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY), new InputOption('details'), new InputOption('list'), new InputOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
        ])));
        $report = new ServerReport(
            $this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']), true, null,
            ['firewall' => Result::fail('SSH (22/tcp) is open to everyone')->withHint("Restart it: composer server setup web\nWhy: composer server run web -- sudo ufw status")],
            ['firewall' => 'security'], 0.1, ['firewall' => 'access'],
        );
        (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report, 'shop' => $report], 9.24);
        $two = $out->fetch();
        $this->assertSame(2, substr_count($two, 'Unhealthy Server "web" shop.example.com · 1 failed'));
        $this->assertSame(1, substr_count($two, '9.2s. '.LocalTime::now()->format('M j, Y')), 'the time of all of them, once');

        (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report], 9.24);
        $lines = preg_split('/\R/', $out->fetch());
        $this->assertCount(1, preg_grep('/^✗ Unhealthy Server "web" shop\.example\.com · 1 failed$/u', $lines), implode("\n", $lines));
        $this->assertSame(1, count(preg_grep('/1 failure/', $lines)), 'the count is said once');
        $this->assertSame('', $lines[0]);
        $this->assertStringStartsWith('✗ Unhealthy', $lines[1], 'no heading above it');
        $this->assertSame([
            '  system',
            '            ✓ alias           web',
            '            ✓ type            laravel-caddy',
            '  access',
            '            ✗ firewall        SSH (22/tcp) is open to everyone',
        ], array_slice($lines, 2, 5));

        // Which server it is stands among the checks of system, by name too.
        $report = new ServerReport($report->server, true, null, ['names' => Result::fail('x'), 'disk' => Result::ok('x'), 'time' => Result::ok('x'), 'ssh' => Result::ok('x')], [], 0.1, ['names' => 'check', 'disk' => 'system', 'time' => 'system', 'ssh' => 'access']);
        (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report], 1.0);
        preg_match_all('/^(?: {12}[✓✗] | {2})([a-z]+)(?= |$)/mu', $out->fetch(), $m);
        $this->assertSame(['check', 'names', 'system', 'alias', 'disk', 'time', 'type', 'access', 'ssh'], $m[1]);

        $row = array_values(array_filter($lines, fn ($l) => str_contains($l, 'firewall')))[0];
        $fix = array_values(array_filter($lines, fn ($l) => str_contains($l, 'composer server setup web')))[0];
        $why = array_values(array_filter($lines, fn ($l) => str_contains($l, 'composer server run web')))[0];

        $this->assertSame(mb_strpos($row, 'SSH (22/tcp)'), mb_strpos($fix, 'composer server setup web'), 'the command is in the message column');
        $this->assertSame(14, mb_strpos($fix, '→'), 'the arrow sits under the check name');
        $this->assertStringContainsString('→ Fix ', $fix);
        $this->assertStringContainsString('(restart it)', $fix);
        $this->assertStringContainsString('→ Why ', $why);
        $at = array_search($why, $lines, true);
        $this->assertSame('              → Excuse        composer server excuse --server=web --check=firewall', $lines[$at + 1], 'after what fixes it, in the same columns');
    }
}
