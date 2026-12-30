<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Health\Status;

/** --status=warn,fail: only checks with these results. The same values, and the same refusal of any other, in every command that has it. */
trait ByStatus
{
    /** What is wrong with --status, or null: a value it doesn't know must not look like "nothing found". */
    protected function wrongStatus(): ?string
    {
        if ((array) $this->option('status') === []) {
            return null;
        }
        $given = $this->statusValues();
        $wrong = array_values(array_filter($given, fn (string $value) => self::statuses($value) === []));

        $valid = 'Valid values: '.implode(', ', array_column(Status::cases(), 'value')).', not-ok';

        return match (true) {
            $given === [] => "--status needs a value. {$valid}",
            $wrong !== [] => "--status={$wrong[0]} is not valid. {$valid}",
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
        $given = $this->statusValues();

        return $given === [] ? null : array_merge(...array_map(self::statuses(...), $given));
    }

    /** @return list<string> */
    protected function statusValues(): array
    {
        $values = array_map('trim', explode(',', implode(',', (array) $this->option('status'))));

        return array_values(array_unique(array_filter($values, fn (string $value) => $value !== '')));
    }

    /**
     * The results one value stands for; none for a value that isn't valid.
     *
     * @return list<Status>
     */
    private static function statuses(string $value): array
    {
        if ($value === 'not-ok') {
            return [Status::Warn, Status::Fail, Status::Excused, Status::Skip];
        }
        $status = Status::tryFrom($value);

        return $status === null ? [] : [$status];
    }
}
