<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\OutputStyle;
use ReflectionProperty;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Every question server-kit asks starts with a yellow ? (and loses its own trailing ?): you can see at a glance
 * that input is needed. Only for server: commands, so the rest of the host app's artisan is left as it was.
 */
class MarkedOutputStyle extends OutputStyle
{
    public const MARK = '<fg=yellow;options=bold>?</>';

    /** Questions right under each other, without the blank lines around them. */
    public bool $tight = false;

    private InputInterface $in;

    public function __construct(InputInterface $input, OutputInterface $output)
    {
        parent::__construct($input, $output);
        $this->in = $input;
    }

    /** Is this one of server-kit's commands? One that another command calls has its name last, so not as the first argument. */
    public function ours(): bool
    {
        $name = $this->in->hasArgument('command') ? $this->in->getArgument('command') : null;

        return str_starts_with((string) ($name ?? $this->in->getFirstArgument()), 'server:');
    }

    public function askQuestion(Question $question): mixed
    {
        if ($this->ours()) {
            $text = self::marked($question->getQuestion());
            if ($text !== $question->getQuestion()) {
                (new ReflectionProperty(Question::class, 'question'))->setValue($question, $text);
            }
            // The answer is typed on the question's own line (after Laravel put its helper in: ours replaces it).
            (new ReflectionProperty(SymfonyStyle::class, 'questionHelper'))->setValue($this, new InlineQuestionHelper);
            if ($this->tight && $this->in->isInteractive()) {
                return (new InlineQuestionHelper)->ask($this->in, $this, $question);
            }
        }

        return parent::askQuestion($question);
    }

    /** "Roll back?" becomes "? Roll back". "Choose" (the line under a titled list) stays as it is, and so does nothing: a question asked again. */
    public static function marked(string $text): string
    {
        if ($text === '' || $text === 'Choose' || str_starts_with($text, self::MARK)) {
            return $text;
        }

        return self::MARK.' '.self::plain($text);
    }

    /** The question without the ? it ends in: the mark says it already. */
    public static function plain(string $text): string
    {
        $text = rtrim($text);

        return str_ends_with($text, '?') ? rtrim(substr($text, 0, -1)) : $text;
    }
}
