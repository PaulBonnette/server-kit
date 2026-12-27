<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use PaulBonnette\ServerKit\Console\AuditCommand;
use PaulBonnette\ServerKit\Console\HealthCommand;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\LocalTime;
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
        $command->setInput(new ArrayInput($options, new InputDefinition([new InputOption('warn')])));

        return strip_tags((string) (new \ReflectionMethod($command, 'lastLine'))->invoke($command, $reports));
    }

    private function report(array $results, bool $reachable = true): ServerReport
    {
        return new ServerReport($this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']), $reachable, null, $results);
    }

    public function test_the_last_line_counts_and_points_at_the_advice(): void
    {
        $says = $this->said(['web' => $this->report(['a' => Result::fail('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')])]);
        $this->assertSame('1 failure, 2 warnings.  → Follow the advice above to fix them, or: composer server excuse --server=web --check=NAME  (--warn shows only these)', $says);

        $this->assertSame('3 warnings.  → Follow the advice above to fix them, or: composer server excuse --server=web --check=NAME  (--warn shows only these)', $this->said(['web' => $this->report(['a' => Result::warn('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')])]));
        $this->assertSame('1 warning.  → Follow the advice above to fix it, or: composer server excuse --server=web --check=a  (--warn shows only this)', $this->said(['web' => $this->report(['a' => Result::warn('x')])]));
        $this->assertSame('2 failures.  → Follow the advice above to fix them, or: composer server excuse --server=web --check=NAME  (--warn shows only these)', $this->said(['web' => $this->report(['a' => Result::fail('x'), 'b' => Result::fail('y')])]));
        $this->assertSame('1 failure.  → Follow the advice above to fix it  (--warn shows only this)', $this->said(['web' => $this->report([], reachable: false)]), 'a server that does not answer');

        // Nothing that can be excused: a warning at the lowest it can go, and a problem health has itself.
        $this->assertStringNotContainsString('excuse', $this->said(['web' => $this->report(['leaked-secrets' => Result::warn('x'), 'names' => Result::fail('y')])]));
        $this->assertStringContainsString('--check=leaked-secrets', $this->said(['web' => $this->report(['leaked-secrets' => Result::fail('x')])]));

        // More than one server: how many of them.
        $this->assertSame('1 server with failures. 2 warnings on 1 server.  → Follow the advice above to fix them, or: composer server excuse --server=web --check=NAME  (--warn shows only these)', $this->said([
            'web' => $this->report(['a' => Result::fail('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')]),
            'shop' => $this->report(['a' => Result::ok('fine')]),
        ]));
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
        ] as $url => $shown) {
            $this->assertSame("\"web\" {$shown}", $this->subject(['url' => $url]), $url);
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

    public function test_a_group_is_named_once(): void
    {
        $groups = function (array $results, array $groups, array $options = []): array {
            $command = new HealthCommand;
            $out = new BufferedOutput;
            $command->setLaravel($this->app);
            $command->setOutput(new OutputStyle(new ArrayInput([]), $out));
            $command->setInput(new ArrayInput($options, new InputDefinition([new InputOption('warn'), new InputOption('details'), new InputOption('list')])));
            $report = new ServerReport($this->server([]), true, null, $results, [], 0.1, $groups);
            (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report], 0.1);
            preg_match_all('/^  ([a-z]+)$/m', $out->fetch(), $m);

            return $m[1];
        };
        $ok = Result::ok('x');
        $this->assertSame(['check', 'system', 'app'], $groups(['names' => Result::fail('x'), 'os' => $ok, 'disk' => $ok, 'env' => $ok], ['names' => 'check', 'os' => 'system', 'disk' => 'system', 'env' => 'app']));
        $this->assertSame(['check', 'system'], $groups(['names' => Result::fail('x')], ['names' => 'check']));
        $this->assertSame(['app'], $groups(['os' => $ok, 'env' => Result::warn('x')], ['os' => 'system', 'env' => 'app'], ['--warn' => true]));
    }

    public function test_a_healthy_report_and_warn(): void
    {
        $this->assertSame('1 failure.  → Follow the advice above to fix it, or: composer server excuse --server=web --check=a', $this->said(['web' => $this->report(['a' => Result::fail('x')])], ['--warn' => true]));
        $this->assertSame('No failures, no warnings.', $this->said(['web' => $this->report(['a' => Result::ok('fine')])]));
    }

    public function test_a_problem_shows_its_fix_as_an_arrow_row_under_the_check_name(): void
    {
        $out = new BufferedOutput;
        $command = new HealthCommand;
        $command->setOutput(new OutputStyle(new ArrayInput([]), $out));
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput([], new InputDefinition([
            new InputOption('warn'), new InputOption('details'), new InputOption('list'),
        ])));
        $report = new ServerReport(
            $this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']), true, null,
            ['firewall' => Result::fail('SSH (22/tcp) is open to everyone')->withHint("Restart it: composer server setup web\nWhy: composer server run web -- sudo ufw status")],
            ['firewall' => 'security'], 0.1, ['firewall' => 'access'],
        );
        (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report, 'shop' => $report], 9.24);
        $two = $out->fetch();
        $this->assertSame(2, substr_count($two, 'Unhealthy Server "web" shop.example.com · 1 failed'));
        $this->assertSame(2, substr_count($two, '✓ duration        0.1s'), 'each server its own time');

        (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report], 9.24);
        $lines = preg_split('/\R/', $out->fetch());
        $this->assertCount(1, preg_grep('/^✗ Unhealthy Server "web" shop\.example\.com · 1 failed$/u', $lines), implode("\n", $lines));
        $this->assertSame(1, count(preg_grep('/1 failure/', $lines)), 'the count is said once');
        $this->assertSame('', $lines[0]);
        $this->assertStringStartsWith('✗ Unhealthy', $lines[1], 'no heading above it');
        $this->assertSame([
            '  check',
            '            ✓ at              '.LocalTime::now()->format('M j, Y'),
            '            ✓ duration        9.2s',
            '  system',
            '            ✓ alias           web',
            '            ✓ type            laravel-caddy',
            '  access',
            '            ✗ firewall        SSH (22/tcp) is open to everyone',
        ], array_slice($lines, 2, 8));
        $row = array_values(array_filter($lines, fn ($l) => str_contains($l, 'firewall')))[0];
        $fix = array_values(array_filter($lines, fn ($l) => str_contains($l, 'composer server setup web')))[0];
        $why = array_values(array_filter($lines, fn ($l) => str_contains($l, 'composer server run web')))[0];

        $this->assertSame(mb_strpos($row, 'SSH (22/tcp)'), mb_strpos($fix, 'composer server setup web'), 'the command is in the message column');
        $this->assertSame(14, mb_strpos($fix, '→'), 'the arrow sits under the check name');
        $this->assertStringContainsString('→ Fix ', $fix);
        $this->assertStringContainsString('(restart it)', $fix);
        $this->assertStringContainsString('→ Why ', $why);
    }
}
