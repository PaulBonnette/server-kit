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
    private function said(array $reports): string
    {
        $out = new BufferedOutput;
        $command = new HealthCommand;
        $command->setOutput(new OutputStyle(new ArrayInput([]), $out));
        (new \ReflectionMethod($command, 'offerFixes'))->invoke($command, $reports);

        return trim($out->fetch());
    }

    private function report(array $results, bool $reachable = true): ServerReport
    {
        return new ServerReport($this->server(['url' => 'shop.example.com', 'source' => 'git@github.com:you/shop.git']), $reachable, null, $results);
    }

    public function test_the_last_line_counts_and_points_at_the_advice(): void
    {
        $says = $this->said(['web' => $this->report(['a' => Result::fail('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')])]);
        $this->assertSame('1 server with failures. 2 warnings on 1 server.  → Follow advice to fix server health', $says);

        $this->assertSame('3 warnings on 1 server.  → Follow advice to fix server health', $this->said(['web' => $this->report(['a' => Result::warn('x'), 'b' => Result::warn('y'), 'c' => Result::warn('z')])]));
        $this->assertSame('1 warning on 1 server.  → Follow advice to fix server health', $this->said(['web' => $this->report(['a' => Result::warn('x')])]));
    }

    public function test_a_healthy_report_says_nothing(): void
    {
        $this->assertSame('', $this->said(['web' => $this->report(['a' => Result::ok('fine')])]));
    }
}
