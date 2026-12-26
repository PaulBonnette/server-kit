<?php

namespace PaulBonnette\ServerKit\Console;

/**
 * Questions as a numbered list, the same everywhere: the answer is a number, the default is the number shown in
 * "Choose [1]", and 0 is the option that changes nothing.
 */
trait PicksFromLists
{
    /**
     * One question with its options listed, the answer being what to do. A null label is not offered; with one option
     * left (the first run has nothing to leave as it is) it is stated, not asked. The default and the current
     * state are marked in the list; --yes takes the default.
     *
     * @param  array<string, ?string>  $options  id => label
     */
    private function pick(string $title, array $options, string $default, ?string $current = null): string
    {
        $slots = array_keys($options);   // a number per option, whether it is offered or not: 0 is always "Leave as is"
        $options = array_filter($options, fn ($label) => $label !== null);
        $this->newLine();
        if (count($options) === 1) {
            $this->line("<options=bold>▸ {$title}</> ".reset($options));

            return (string) array_key_first($options);
        }
        $labels = [];
        foreach ($options as $id => $label) {
            $labels[$id] = $label.($id === $default ? ' (default)' : '').($id === $current ? ' (currently)' : '');
        }
        if ($this->hasOption('yes') && $this->option('yes')) {
            return $default;
        }
        // The list, then "Choose [1]:": only the number is shown as the default, since the labels are long.
        $fallback = (int) array_search($default, $slots, true);
        $this->line(MarkedOutputStyle::MARK.' <options=bold>'.MarkedOutputStyle::plain($title).'</>');
        foreach ($labels as $id => $label) {
            $this->line('  ['.array_search($id, $slots, true)."] {$label}");
        }
        $offered = array_map(fn ($id) => (int) array_search($id, $slots, true), array_keys($labels));
        while (true) {
            $answer = trim((string) $this->ask('Choose', (string) $fallback));
            if (ctype_digit($answer) && in_array((int) $answer, $offered, true)) {
                return (string) $slots[(int) $answer];
            }
            $this->line('  <fg=red>✗</> Type one of the numbers shown ('.implode(', ', $offered).'), or press Enter for '.$fallback.'.');
        }
    }

    /** A yes/no as a list: 0 is No (changes nothing), 1 is Yes; --yes takes the default. */
    private function yesNo(string $question, bool $default = true): bool
    {
        return $this->pick($question, ['no' => 'No', 'yes' => 'Yes'], $default ? 'yes' : 'no') === 'yes';
    }
}
