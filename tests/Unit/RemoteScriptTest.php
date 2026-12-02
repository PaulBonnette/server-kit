<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\RemoteScript;
use PHPUnit\Framework\TestCase;

class RemoteScriptTest extends TestCase
{
    public function test_build_and_parse_round_trip_with_real_bash(): void
    {
        $script = RemoteScript::build([
            'one' => 'echo hello; echo world',
            'two' => 'echo oops >&2; exit 3',
            'three' => 'asroot true 2>/dev/null; echo "root=$?"',
        ]);

        $out = shell_exec('bash -s <<\'__SK__\''."\n".$script.'__SK__'."\n");
        $parsed = RemoteScript::parse((string) $out);

        $this->assertSame("hello\nworld", $parsed['outputs']['one']->text);
        $this->assertSame(0, $parsed['outputs']['one']->exitCode);
        $this->assertSame('oops', $parsed['outputs']['two']->text);
        $this->assertSame(3, $parsed['outputs']['two']->exitCode);
        $this->assertArrayHasKey('three', $parsed['outputs']);
        $this->assertGreaterThan(1700000000, $parsed['now']);
    }

    public function test_a_command_that_exits_does_not_stop_the_rest(): void
    {
        $script = RemoteScript::build(['a' => 'exit 0', 'b' => 'echo still-here']);
        $parsed = RemoteScript::parse((string) shell_exec('bash -s <<\'__SK__\''."\n".$script.'__SK__'."\n"));

        $this->assertSame('still-here', $parsed['outputs']['b']->text);
    }
}
