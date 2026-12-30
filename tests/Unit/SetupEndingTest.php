<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use PaulBonnette\ServerKit\Console\SetupCommand;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** How setup ends: the checks as health shows them, how it went, and what to remember. */
class SetupEndingTest extends TestCase
{
    private const LOCKED_OUT = 'i Remember    https://github.com/PaulBonnette/server-kit#if-you-are-locked-out  (if SSH ever stops letting you in)';

    /**
     * @param  array<string, Result>  $results
     * @return list<string>
     */
    private function ending(array $results): array
    {
        $server = $this->server();
        $groups = ['disk' => 'system', 'access' => 'access', 'dns' => 'website', 'http' => 'website'];
        $command = new SetupCommand;
        $out = new BufferedOutput;
        $command->setLaravel($this->app);
        $command->setOutput(new OutputStyle(new ArrayInput([]), $out));
        (new \ReflectionMethod($command, 'ending'))->invoke($command, $server, new ServerReport($server, true, null, $results, groups: $groups));

        return explode("\n", trim($out->fetch()));
    }

    public function test_all_is_well(): void
    {
        $this->assertSame([
            'system',
            '            ✓ disk            fine',
            '  access',
            '            ✓ access          2 keys',
            '',
            '✓ 2 checks passed. No failures. No warnings.',
            '✓ web is set up.',
            '',
            self::LOCKED_OUT,
        ], $this->ending(['disk' => Result::ok('fine'), 'access' => Result::ok('2 keys')]));
    }

    public function test_a_single_key_gets_the_command_for_a_second_one(): void
    {
        $said = $this->ending(['access' => Result::warn('1 key')->withHint('Run: composer server key --server=web')]);
        $this->assertContains('              → Fix           composer server key --server=web', $said);
        $this->assertSame([
            '! 1 warning.  → Follow the advice above',
            '✓ web is set up.',
            '',
            self::LOCKED_OUT,
            'i Remember    composer server key --server=web --add=~/.ssh/backup_ed25519.pub  (a second way in)',
        ], array_slice($said, -5));
    }

    public function test_a_failure_is_said_at_the_end(): void
    {
        $said = $this->ending(['disk' => Result::ok('fine'), 'dns' => Result::fail('no address')]);
        $this->assertSame(['✗ 1 check passed. 1 failure.  → Follow the advice above', '! web is set up, but some checks fail', '', self::LOCKED_OUT], array_slice($said, -4));
        $this->assertContains('! web is set up, but some checks fail  (app-env and http only pass after the first deploy)', $this->ending(['http' => Result::fail('502')]));
    }

    public function test_each_thing_to_remember_can_be_copied_by_itself(): void
    {
        foreach (array_keys(Access::remember($this->server(), true)) as $what) {
            $this->assertMatchesRegularExpression('~^(https://\S+|composer server [^()]+)$~', $what);
        }
    }
}
