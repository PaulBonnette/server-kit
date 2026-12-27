<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\QuestionHelper;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;

/**
 * A question and its answer on the same line: "? Roll back (yes/no) [no]: y". Saves two lines a question. A long one
 * would push the answer to the edge of the window or past it, so that goes on a line of its own, after a colon.
 */
class InlineQuestionHelper extends QuestionHelper
{
    /** The most a question may take up, with its default, to have the answer behind it. */
    public const LONG = 60;

    #[\Override]
    protected function writePrompt(OutputInterface $output, Question $question): void
    {
        if ($question instanceof ChoiceQuestion) {
            parent::writePrompt($output, $question);

            return;
        }
        $text = rtrim(OutputFormatter::escapeTrailingBackslash($question->getQuestion()));
        [$text, $note] = explode("\n", $text, 2) + [1 => ''];   // what follows a line break is a note under the question
        $text = rtrim(rtrim($text, ':'));
        if ($text === '') {   // asked again: the question is still on screen
            $output->write('  <info>:</info> ');

            return;
        }
        $default = $question->getDefault();

        $suffix = match (true) {
            $question instanceof ConfirmationQuestion => ' (yes/no) [<comment>'.($default ? 'yes' : 'no').'</comment>]',
            $default === null || $default === '' => '',
            default => ' [<comment>'.OutputFormatter::escape((string) $default).'</comment>]',
        };

        if ($note !== '' || Helper::width(Helper::removeDecoration($output->getFormatter(), $text.$suffix)) > self::LONG) {
            $suffix = str_replace(['[<comment>', '</comment>]'], ['[ <comment>', '</comment> ]'], $suffix);
            $output->writeln("  <info><options=bold>{$text}</>{$suffix}</info>");
            $note === '' || $output->writeln("    <fg=gray>{$note}</>");
            $output->write('  <info>:</info> ');

            return;
        }
        $output->write("  <info><options=bold>{$text}</>{$suffix}:</info> ");
    }
}
