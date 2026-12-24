<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Console\MarkedOutputStyle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

class MarkedQuestionTest extends TestCase
{
    private function ask(string $command, string $answers, callable $use): string
    {
        $input = new ArrayInput(['command' => $command], new InputDefinition([new InputArgument('command')]));
        $input->setInteractive(true);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $answers);
        rewind($stream);
        $input->setStream($stream);
        $output = new BufferedOutput(decorated: false);
        $use(new MarkedOutputStyle($input, $output));

        return $output->fetch();
    }

    public function test_a_question_starts_with_the_mark_and_loses_its_own_question_mark(): void
    {
        $out = $this->ask('server:rollback', "y\n", fn ($style) => $style->confirm('Roll back?', false));
        $this->assertStringContainsString('? Roll back (yes/no) [no]: ', $out, 'the answer goes on the same line');
        $this->assertStringNotContainsString('Roll back?', $out);
        $this->assertStringNotContainsString('❯', $out);

        $out = $this->ask('server:deploy', "hello\n", fn ($style) => $style->ask('Commit message', 'x'));
        $this->assertStringContainsString('? Commit message [x]: ', $out);
    }

    public function test_choose_stays_as_it_is_and_other_commands_are_left_alone(): void
    {
        $this->assertSame('Choose', MarkedOutputStyle::marked('Choose'));
        $this->assertSame('? Which server', strip_tags(str_replace(['<fg=yellow;options=bold>', '</>'], ['', ''], MarkedOutputStyle::marked('Which server?'))));

        $out = $this->ask('migrate', "y\n", fn ($style) => $style->confirm('Really?', false));
        $this->assertStringContainsString('Really?', $out);
        $this->assertStringNotContainsString('? Really', $out);
    }

    public function test_a_list_title_loses_its_trailing_question_mark(): void
    {
        $this->assertSame('How will x obtain its certificate', MarkedOutputStyle::plain('How will x obtain its certificate?'));
        $this->assertSame('Testing', MarkedOutputStyle::plain('Testing'));
    }
}
