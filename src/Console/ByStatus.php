<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Health\Status;

/**
 * --status=warn,fail: only checks with these results; --not-status=ok,skip: all but these. The same values, and the
 * same refusal of any other, in every command that has them.
 */
trait ByStatus
{
    /** What is wrong with --status or --not-status, or null: a value it doesn't know must not look like "nothing found". */
    protected function wrongStatus(): ?string
    {
        $used = array_values(array_filter(['status', 'not-status'], fn (string $option) => (array) $this->option($option) !== []));
        if ($used === []) {
            return null;
        }
        if (count($used) === 2) {
            return "--status and --not-status don't go together. Use one: --status for the results to show, --not-status for those to leave out.";
        }
        $given = $this->statusValues($used[0]);
        $all = array_column(Status::cases(), 'value');
        $wrong = array_values(array_diff($given, $all));
        $valid = 'Valid values: '.implode(', ', $all);

        return match (true) {
            $given === [] => "--{$used[0]} needs a value. {$valid}",
            $wrong !== [] => "--{$used[0]}={$wrong[0]} is not valid. {$valid}",
            $used[0] === 'not-status' && array_diff($all, $given) === [] => '--not-status with every value leaves nothing to show. Take out the ones you want to see.',
            default => null,
        };
    }

    /**
     * The only results to show, or null for all of them.
     *
     * @return list<Status>|null
     */
    protected function only(): ?array
    {
        [$show, $hide] = [$this->statusValues('status'), $this->statusValues('not-status')];

        return $show === [] && $hide === [] ? null : array_values(array_filter(
            Status::cases(),
            fn (Status $status) => $show === [] ? ! in_array($status->value, $hide, true) : in_array($status->value, $show, true),
        ));
    }

    /** What was asked for, as it is typed: --status=warn,fail */
    protected function statusOption(): string
    {
        $option = $this->statusValues('status') === [] ? 'not-status' : 'status';

        return "--{$option}=".implode(',', $this->statusValues($option));
    }

    /** @return list<string> */
    private function statusValues(string $option): array
    {
        $values = array_map('trim', explode(',', implode(',', (array) $this->option($option))));

        return array_values(array_unique(array_filter($values, fn (string $value) => $value !== '')));
    }
}
