<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Probes;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Stats\Trend;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class StatsTest extends TestCase
{
    public function test_days_group_into_weeks_from_monday_with_the_change_a_day(): void
    {
        $line = fn (string $date, int $visitors, array $pages = []) => json_encode(['date' => $date, 'visitors' => $visitors, 'page_views' => $visitors * 2,
            'requests' => $visitors * 5, 'bytes' => 1000, 'not_found' => 1, 'bot_requests' => 3, 'pages' => $pages, 'referrers' => []]);
        $jsonl = implode("\n", [
            $line('2026-12-06', 10, [['/', 4]]),          // a Sunday: the week of Monday 2026-11-30
            'not json',
            $line('2026-12-07', 20, [['/', 5], ['/play', 9]]),   // Monday
            $line('2026-12-08', 40, [['/play', 2]]),
            $line('2026-12-07', 20, [['/', 5], ['/play', 9]]),   // the same day twice counts once
        ]);

        $weeks = Trend::periods(Trend::parse($jsonl), 'week');
        $this->assertSame(['2026-11-30', '2026-12-07'], array_column($weeks, 'period'));
        $this->assertSame([1, 2], array_column($weeks, 'days'));
        $this->assertSame([10, 60], array_column($weeks, 'visitors'));
        $this->assertNull($weeks[0]['change']);
        $this->assertEqualsWithDelta(200.0, $weeks[1]['change'], 0.01, '30 a day against 10 a day');
        $this->assertSame(['/play' => 11, '/' => 5], $weeks[1]['pages'], 'most visited first');

        $months = Trend::periods(Trend::parse($jsonl), 'month');
        $this->assertSame(['2026-12'], array_column($months, 'period'));
        $this->assertSame(70, $months[0]['visitors']);
        $this->assertNull($months[0]['attacks'], 'not counted then');
        $counted = Trend::periods(Trend::parse($jsonl."\n".json_encode(['date' => '2026-12-09', 'attacks' => 7, 'attack_paths' => [['/.env', 7]]])), 'month');
        $this->assertSame([7, ['/.env' => 7]], [$counted[0]['attacks'], $counted[0]['attack_paths']]);
        $this->assertSame('1.5 KB', Trend::bytes(1500));
    }

    public function test_the_daily_script_writes_finished_days_without_addresses(): void
    {
        if ((new ExecutableFinder)->find('python3') === null) {
            $this->markTestSkipped('no python3');
        }
        $dir = sys_get_temp_dir().'/server-kit-stats-'.getmypid();
        @mkdir($dir);
        $entry = fn (float $ts, string $ip, string $ua, string $uri, int $status = 200, string $type = 'text/html', string $ref = '') => json_encode([
            'ts' => $ts, 'request' => ['remote_ip' => $ip, 'method' => 'GET', 'host' => 'example.com', 'user' => 'deploy', 'uri' => $uri,
                'headers' => array_filter(['User-Agent' => [$ua], 'Referer' => $ref !== '' ? [$ref] : null])],
            'status' => $status, 'size' => 100, 'resp_headers' => ['Content-Type' => [$type]]]);
        $yesterday = time() - 86400;
        file_put_contents("{$dir}/access.log", implode("\n", [
            $entry($yesterday, '198.51.100.7', 'Firefox', '/?q=1', ref: 'https://news.example.org/a'),
            $entry($yesterday, '198.51.100.7', 'Firefox', '/app.js', type: 'text/javascript'),
            $entry($yesterday, '198.51.100.8', 'Chrome', '/nope', 404),
            $entry($yesterday, '198.51.100.9', 'Googlebot/2.1', '/'),
            $entry($yesterday, '203.0.113.66', 'curl/8', '/.env', 404),
            $entry($yesterday, '203.0.113.66', '', '//telescope/requests?x', 403),
            $entry($yesterday, '198.51.100.7', 'server-kit exposed (+x)', '/.env', 404),
            $entry($yesterday, '198.51.100.8', 'Chrome', '/play', ref: 'https://www.example.com/'),
            $entry(time(), '198.51.100.10', 'Chrome', '/today'),
            'not json',
        ])."\n");

        $script = "{$dir}/daily-stats.py";   // next to its attack list, as setup puts them
        copy(dirname(__DIR__, 2).'/resources/daily-stats.py', $script);
        file_put_contents("{$dir}/probes.json", Probes::json());
        $run = new Process(['python3', $script, "{$dir}/access.log", "{$dir}/out/stats.jsonl"]);
        $run->mustRun();
        $summary = (string) file_get_contents("{$dir}/out/stats.jsonl");
        (new Process(['python3', $script, "{$dir}/access.log", "{$dir}/out/stats.jsonl"]))->mustRun();
        $again = (string) file_get_contents("{$dir}/out/stats.jsonl");
        array_map('unlink', glob("{$dir}/out/*") ?: []);
        @rmdir("{$dir}/out");
        array_map('unlink', ["{$dir}/access.log", $script, "{$dir}/probes.json"]);
        @rmdir($dir);

        $day = json_decode(trim($summary), true);
        $this->assertSame(gmdate('Y-m-d', $yesterday), $day['date'], 'today is left until it is over');
        $this->assertSame(2, $day['visitors']);
        $this->assertSame(2, $day['page_views'], 'HTML pages only');
        $this->assertSame(8, $day['requests']);
        $this->assertSame(3, $day['not_found']);
        $this->assertSame(4, $day['bot_requests'], 'server-kit itself is no visitor');
        $this->assertSame([2, 1], [$day['attacks'], $day['attackers']], "health's own questions aren't attacks");
        $this->assertSame([['/.env', 1], ['/telescope', 1]], $day['attack_paths']);
        $this->assertStringNotContainsString('203.0.113', $summary);
        $this->assertSame([['/', 1], ['/play', 1]], $day['pages'], 'no query strings');
        $this->assertSame([['news.example.org', 1]], $day['referrers'], 'its own www. is not a referrer');
        $this->assertStringNotContainsString('198.51.100', $summary, 'no addresses are written');
        $this->assertSame($summary, $again, 'a day already there is not added again');
    }

    public function test_a_new_server_gets_an_empty_summary_so_stats_knows_it_is_set_up(): void
    {
        $dir = sys_get_temp_dir().'/sk-stats-new-'.getmypid();
        @mkdir($dir);
        (new Process(['python3', dirname(__DIR__, 2).'/resources/daily-stats.py', "{$dir}/no-log-yet.log", "{$dir}/out/stats.jsonl"]))->mustRun();

        $this->assertFileExists("{$dir}/out/stats.jsonl", 'stats --trend then says no finished day yet, not that setup is missing');
        $this->assertSame('', file_get_contents("{$dir}/out/stats.jsonl"));
        (new Process(['rm', '-rf', $dir]))->run();
    }

    public function test_setup_keeps_the_daily_summaries_with_a_timer(): void
    {
        $script = Provision::stats();
        $this->assertStringContainsString('command -v goaccess', $script);
        $this->assertStringContainsString('OnCalendar=*-*-* 00:15:00 UTC', $script);
        $this->assertStringContainsString('Persistent=true', $script, 'a day missed while the server was off is added later');
        $this->assertStringContainsString('ExecStart=/usr/bin/python3 /usr/local/lib/server-kit/daily-stats.py /var/log/caddy/access.log /var/lib/server-kit/stats.jsonl', $script);
        $this->assertStringContainsString('put /usr/local/lib/server-kit/probes.json', $script);
        $this->assertStringContainsString('systemctl enable --now server-kit-stats.timer', $script);
        $this->assertStringContainsString('systemctl start server-kit-stats.service', $script, 'the days already in the log are added now');

        $bash = new Process(['bash', '-n']);
        $bash->setInput($script);
        $this->assertSame(0, $bash->run(), $bash->getErrorOutput());
    }
}
