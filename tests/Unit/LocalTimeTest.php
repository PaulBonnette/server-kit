<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Support\Carbon;
use PaulBonnette\ServerKit\Health\Excuse;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Tests\TestCase;

class LocalTimeTest extends TestCase
{
    private string|false $tz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tz = getenv('TZ');
    }

    protected function tearDown(): void
    {
        putenv($this->tz === false ? 'TZ' : "TZ={$this->tz}");
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_an_evening_in_new_york_is_not_tomorrow(): void
    {
        $this->assertSame('UTC', date_default_timezone_get(), 'the project is in UTC, as most are');
        Carbon::setTestNow(Carbon::parse('2026-12-27 00:21:00', 'UTC'));

        putenv('TZ=America/New_York');
        $this->assertSame('2026-12-26 19:21', LocalTime::date('Y-m-d H:i'));
        $this->assertSame('2026-12-26 19:21', LocalTime::date('Y-m-d H:i', 1798330860));
        $this->assertFalse(Excuse::from(['reason' => 'made elsewhere', 'until' => '2026-12-26'], 'backups')->ended, 'its last day is not over yet');

        putenv('TZ=UTC');
        $this->assertSame('2026-12-27', LocalTime::date('Y-m-d'));
        $this->assertTrue(Excuse::from(['reason' => 'made elsewhere', 'until' => '2026-12-26'], 'backups')->ended);
    }

    public function test_the_zone_is_the_computers(): void
    {
        $dir = sys_get_temp_dir().'/server-kit-zone-'.getmypid();
        mkdir("{$dir}/zoneinfo/America", 0700, true);
        touch("{$dir}/zoneinfo/America/New_York");
        symlink("{$dir}/zoneinfo/America/New_York", "{$dir}/localtime");
        file_put_contents("{$dir}/timezone", "Europe/Paris\n");
        try {
            putenv('TZ');
            $zone = fn (string $link, string $file) => LocalTime::zone("{$dir}/{$link}", "{$dir}/{$file}")->getName();
            $this->assertSame('America/New_York', $zone('localtime', 'timezone'));
            $this->assertSame('Europe/Paris', $zone('none', 'timezone'));
            $this->assertSame('UTC', $zone('none', 'none'), "neither: the project's");
            putenv('TZ=:Asia/Tokyo');
            $this->assertSame('Asia/Tokyo', $zone('localtime', 'timezone'));
            putenv('TZ=nonsense/zone');
            $this->assertSame('America/New_York', $zone('localtime', 'timezone'));
        } finally {
            array_map(unlink(...), ["{$dir}/localtime", "{$dir}/timezone", "{$dir}/zoneinfo/America/New_York"]);
            array_map(rmdir(...), ["{$dir}/zoneinfo/America", "{$dir}/zoneinfo", $dir]);
        }
    }

    public function test_every_date_comes_from_local_time(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getFilename() !== 'LocalTime.php') {
                $this->assertDoesNotMatchRegularExpression('/(?<![:>\w$])(?<!function )(date\(|now\(\)|today\(\))/', (string) file_get_contents($file->getPathname()), "{$file->getFilename()}: use LocalTime");
            }
        }
    }
}
