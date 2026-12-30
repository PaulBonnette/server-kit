<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\RemoteScript;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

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

    /**
     * @param  array<string, string>  $commands
     * @param  list<string>  $slow
     */
    private function outputs(array $commands, array $slow = []): array
    {
        $process = new Process(['bash', '-s'], input: RemoteScript::build($commands, $slow), timeout: 30);
        $process->run();

        return RemoteScript::parse($process->getOutput())['outputs'];
    }

    public function test_a_few_commands_run_at_the_same_time_and_each_output_stays_whole(): void
    {
        $dir = sys_get_temp_dir().'/sk-at-once-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $commands = [];
        for ($i = 0; $i < 12; $i++) {
            // Notes how many run while it does; more text than a pipe holds (64 KB).
            $commands["c{$i}"] = "touch {$dir}/{$i}; sleep 0.2; ls {$dir} | wc -l; rm {$dir}/{$i}; for n in \$(seq 9000); do echo \"c{$i} line \$n\"; done; exit {$i}";
        }
        $outputs = $this->outputs($commands);
        rmdir($dir);

        $this->assertSame(array_keys($commands), array_keys($outputs));
        $most = 0;
        for ($i = 0; $i < 12; $i++) {
            $lines = explode("\n", $outputs["c{$i}"]->text);
            $most = max($most, (int) array_shift($lines));
            $this->assertCount(9000, $lines);
            $this->assertSame([], preg_grep("/^c{$i} line \\d+$/", $lines, PREG_GREP_INVERT), 'nothing of another check');
            $this->assertSame($i, $outputs["c{$i}"]->exitCode);
        }
        $this->assertGreaterThan(1, $most, 'at the same time');
        $this->assertLessThanOrEqual(RemoteScript::AT_ONCE, $most, 'but a few');
    }

    public function test_output_without_a_new_line_at_the_end_is_read(): void
    {
        $outputs = $this->outputs(['a' => 'printf half', 'b' => 'case x in x) echo "a) b";; esac', 'c' => "cat <<'X'\n(\nX"]);
        $this->assertSame(['half', 'a) b', '('], array_map(fn ($o) => $o->text, array_values($outputs)));
        $this->assertSame([], $this->outputs([]));
    }

    public function test_no_check_waits_for_a_slow_one(): void
    {
        $dir = sys_get_temp_dir().'/sk-slow-'.bin2hex(random_bytes(4));
        mkdir($dir);
        // Ends when all the others have: it would never, if one of them waited for it.
        $commands = ['a' => 'echo a'];
        $commands['long'] = "for _ in \$(seq 100); do [ \$(ls {$dir} | wc -l) = 9 ] && break; sleep 0.05; done; ls {$dir} | wc -l";
        for ($i = 1; $i <= 9; $i++) {
            $commands["c{$i}"] = "touch {$dir}/{$i}; echo {$i}";
        }
        $outputs = $this->outputs($commands, ['long', 'not-here']);
        (new Process(['rm', '-rf', $dir]))->run();
        $this->assertSame('9', $outputs['long']->text);
        $this->assertEqualsCanonicalizing(array_keys($commands), array_keys($outputs));

        foreach ([1, 2, 3, 4, 5, 9] as $count) {   // every one is printed once, however many are slow
            $commands = array_combine(array_map(fn ($i) => "c{$i}", range(1, $count)), array_map(fn ($i) => "echo {$i}", range(1, $count)));
            foreach ([0, 1, 2, $count] as $slow) {
                $script = RemoteScript::build($commands, array_slice(array_keys($commands), 0, $slow));
                $this->assertSame($count, substr_count($script, 'cat <&'));
                $texts = array_map(fn ($output) => $output->text, $this->outputs($commands, array_slice(array_keys($commands), 0, $slow)));
                ksort($texts);
                $this->assertSame(array_map(strval(...), range(1, $count)), array_values($texts), "{$slow} of {$count}");
            }
        }
    }

    public function test_checks_with_the_same_command_share_it(): void
    {
        $outputs = $this->outputs(['a' => 'echo $RANDOM$RANDOM', 'b' => 'echo b', 'c' => 'echo $RANDOM$RANDOM'], ['c']);
        $this->assertEqualsCanonicalizing(['a', 'b', 'c'], array_keys($outputs));
        $this->assertSame($outputs['a']->text, $outputs['c']->text);
        $this->assertSame('b', $outputs['b']->text);
    }
}
