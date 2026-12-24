<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\QuestionHelper;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;

/** A question and its answer on the same line: "? Roll back (yes/no) [no]: y". Saves two lines a question. */
class InlineQuestionHelper extends QuestionHelper
{
    #[\Override]
    protected function writePrompt(OutputInterface $output, Question $question): void
    {
        if ($question instanceof ChoiceQuestion) {
            parent::writePrompt($output, $question);

            return;
        }
        $text = rtrim(OutputFormatter::escapeTrailingBackslash($question->getQuestion()));
        $text = rtrim(rtrim($text, ':'));
        $default = $question->getDefault();

        $suffix = match (true) {
            $question instanceof ConfirmationQuestion => ' (yes/no) [<comment>'.($default ? 'yes' : 'no').'</comment>]',
            $default === null || $default === '' => '',
            default => ' [<comment>'.OutputFormatter::escape((string) $default).'</comment>]',
        };

        $output->write("  <info><options=bold>{$text}</>{$suffix}:</info> ");
    }
}
