<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Health\Excuse;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** The line under a check that has an excuse in .env: the reason, or why the excuse doesn't count. */
trait ShowsExcuses
{
    private function excuseLine(Server $server, string $check, Result $result): void
    {
        $excuse = $result->excuse;
        if ($excuse === null) {
            return;
        }
        $command = "composer server excuse --server={$server->name} --check={$check}";
        if ($excuse->problem !== null) {
            $as = $excuse->as === Status::Warn || in_array($check, Excuse::ONLY_WARNING, true) ? 'warning' : 'note';
            // One that ended keeps its reason in sight: is it over, or does it need a new date?
            $was = Excuse::isReason($excuse->reason) ? ': '.OutputFormatter::escape($excuse->reason) : '';
            $this->arrow('Excuse', 'yellow', "ignored, {$excuse->problem}{$was}");
            $this->arrow('Renew', 'yellow', "{$command} --as={$as} --reason=\"why\"  <fg=gray>(or take the excuse out: --as=normal)</>");

            return;
        }
        $reason = OutputFormatter::escape($excuse->reason);
        if ($result->was === null && $result->status !== Status::Note) {   // it passes, or was skipped: nothing to excuse
            if ($result->status === Status::Ok) {
                $this->arrow('Excuse', 'gray', "not needed now, the check passes: {$reason}  <fg=gray>(take it out: {$command} --as=normal)</>");
            }

            return;
        }
        $facts = array_filter([
            $result->was === null || $result->was === $result->status ? null : 'a '.($result->was === Status::Fail ? 'failure' : 'warning').' without this',
            $excuse->since === null ? null : "since {$excuse->since}",
            $excuse->until === null ? null : "until {$excuse->until}",
        ]);
        $this->arrow('Excused', 'blue', "{$reason}  <fg=gray>(".implode(', ', [...$facts, 'still true?']).')</>');
    }

    private function arrow(string $label, string $color, string $text): void
    {
        $this->line(str_repeat(' ', 14)."<fg={$color}>→ {$label}".str_repeat(' ', max(1, 12 - mb_strlen($label)))."</>{$text}");
    }
}
