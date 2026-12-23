<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Deploy\CheckTimings;
use PHPUnit\Framework\TestCase;

class TestingLevelTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sk-timing-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->dir}/*") ?: []);
        rmdir($this->dir);
    }

    public function test_a_menu_line_says_the_time_in_few_characters(): void
    {
        $this->assertSame('~5s', CheckTimings::short(2));
        $this->assertSame('~45s', CheckTimings::short(44));
        $this->assertSame('~1m', CheckTimings::short(60));
        $this->assertSame('~5m', CheckTimings::short(290));
    }

    public function test_what_passed_for_a_commit_is_remembered_and_only_grows(): void
    {
        $timings = new CheckTimings("{$this->dir}/check-times.json");
        $this->assertNull($timings->passed('/p', 'abc'));

        $timings->markPassed('/p', 'abc', 2);
        $timings->markPassed('/p', 'abc', 1);   // a lighter pass never lowers it

        $this->assertSame(2, $timings->passed('/p', 'abc')['level']);
        $this->assertNull($timings->passed('/p', 'def'), 'another commit');
        $this->assertNull($timings->passed('/other', 'abc'), 'another project');
    }
}
