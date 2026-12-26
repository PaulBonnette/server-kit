<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use PaulBonnette\ServerKit\Console\HealthCommand;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class HealthSummaryTest extends TestCase
{
    private function said(array $reports, array $options = []): string
    {
        $command = new HealthCommand;
        $command->setInput(new ArrayInput($options, new \Symfony\Component\Console\Input\InputDefinition([new \Symfony\Component\Console\Input\InputOption('warn')])));

        return strip_tags((string) (new \ReflectionMethod($command, 'lastLine'))->invoke($command, $reports));
    }

    private function report(array $results, bool $reachable = true): ServerReport
    {
        return new ServerReport($this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']), $reachable, null, $results);
    }

    public function test_the_last_line_counts_and_points_at_the_advice(): void
    {
        $says = $this->said(['web' => $this->report(['a' => Result::fail('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')])]);
        $this->assertSame('1 failure, 2 warnings.  → Follow the advice above to fix them  (--warn shows only these)', $says);

        $this->assertSame('3 warnings.  → Follow the advice above to fix them  (--warn shows only these)', $this->said(['web' => $this->report(['a' => Result::warn('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')])]));
        $this->assertSame('1 warning.  → Follow the advice above to fix it  (--warn shows only this)', $this->said(['web' => $this->report(['a' => Result::warn('x')])]));
        $this->assertSame('2 failures.  → Follow the advice above to fix them  (--warn shows only these)', $this->said(['web' => $this->report(['a' => Result::fail('x'), 'b' => Result::fail('y')])]));
        $this->assertSame('1 failure.  → Follow the advice above to fix it  (--warn shows only this)', $this->said(['web' => $this->report([], reachable: false)]), 'a server that does not answer');

        // More than one server: how many of them.
        $this->assertSame('1 server with failures. 2 warnings on 1 server.  → Follow the advice above to fix them  (--warn shows only these)', $this->said([
            'web' => $this->report(['a' => Result::fail('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')]),
            'shop' => $this->report(['a' => Result::ok('fine')]),
        ]));
    }

    public function test_the_heading_names_the_server_and_its_site_with_a_port_that_is_not_80_or_443(): void
    {
        foreach ([
            'example.com' => 'example.com',
            'https://example.com' => 'example.com',
            'http://example.com' => 'example.com',
            'https://example.com:443' => 'example.com',
            'https://example.com:4443' => 'example.com:4443',
            'example.com:4443' => 'example.com:4443',
        ] as $url => $shown) {
            $this->assertSame("\"web\", {$shown}", $this->subject(['url' => $url]), $url);
        }
        $this->assertSame('"web"', $this->subject([]), 'no site: only the name');
    }

    private function subject(array $entry): string
    {
        return (new \ReflectionMethod(HealthCommand::class, 'subject'))->invoke(null, $this->server($entry + ['source' => 'git@github.com:you/shop.git']));
    }

    public function test_a_healthy_report_and_warn(): void
    {
        $this->assertSame('1 failure.  → Follow the advice above to fix it', $this->said(['web' => $this->report(['a' => Result::fail('x')])], ['--warn' => true]));
        $this->assertSame('No failures, no warnings.', $this->said(['web' => $this->report(['a' => Result::ok('fine')])]));
    }

    public function test_a_problem_shows_its_fix_as_an_arrow_row_under_the_check_name(): void
    {
        $out = new BufferedOutput;
        $command = new HealthCommand;
        $command->setOutput(new OutputStyle(new ArrayInput([]), $out));
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput([], new \Symfony\Component\Console\Input\InputDefinition([
            new \Symfony\Component\Console\Input\InputOption('warn'), new \Symfony\Component\Console\Input\InputOption('details'), new \Symfony\Component\Console\Input\InputOption('list'),
        ])));
        $report = new ServerReport(
            $this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']), true, null,
            ['firewall' => Result::fail('SSH (22/tcp) is open to everyone')->withHint("Restart it: composer server setup web\nWhy: composer server run web -- sudo ufw status")],
            ['firewall' => 'security'], 0.1, ['firewall' => 'access'],
        );
        (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report, 'shop' => $report], 9.24);
        $this->assertStringContainsString('Health of 2 servers, checked at '.now()->format('Y-m-d').' in 9.2s', $out->fetch());

        (new \ReflectionMethod($command, 'render'))->invoke($command, ['web' => $report], 9.24);
        $lines = preg_split('/\R/', $out->fetch());
        $this->assertCount(1, preg_grep('/^✗ "web" deploy@203\.0\.113\.9 · laravel-caddy  1 failed$/u', $lines), implode("\n", $lines));
        $this->assertSame(1, count(preg_grep('/1 failure/', $lines)), 'the count is said once');
        $this->assertContains('Health of "web", shop.example.com, checked at '.now()->format('Y-m-d').' in 9.2s', $lines, 'one server is not counted');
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
