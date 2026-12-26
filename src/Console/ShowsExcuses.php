<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * A check with an excuse in .env. Excused: the reason takes the place of what the check found (that is in --details).
 * Otherwise a line under it: the reason for only a warning, or why the excuse doesn't count.
 */
trait ShowsExcuses
{
    /** What a check's line says. */
    private function said(Result $result): string
    {
        $excuse = $result->excuse;
        if ($result->status !== Status::Excused || $excuse === null) {
            return $result->message;
        }
        $until = $excuse->until === null ? 'forever' : "until {$excuse->until}";

        return "<fg={$result->status->color()}>Excused</>: ".OutputFormatter::escape($excuse->reason).'  <fg=gray>('.($excuse->all ? 'all servers, ' : '')."{$until})</>";
    }

    private function excuseLine(Server $server, string $check, Result $result, bool $details = false): void
    {
        $excuse = $result->excuse;
        if ($excuse === null) {
            return;
        }
        $command = 'composer server excuse --server='.($excuse->all ? 'all' : $server->name)." --check={$check}";
        $reason = OutputFormatter::escape($excuse->reason);
        $passes = ! in_array($result->was ?? $result->status, [Status::Fail, Status::Warn], true);
        if ($passes) {
            if ($result->status === Status::Ok && ! $excuse->all) {   // for all: another server may need it
                $this->arrow('gray', 'Excused', "not needed now: {$reason}  <fg=gray>(take it out: {$command} --as=normal)</>");
            }
        } elseif ($excuse->ended) {
            $this->arrow('yellow', 'Excused', "until {$excuse->until}, so not any more: {$reason}");
            $this->arrow('yellow', 'Renew', $command.($excuse->as === Status::Warn ? ' --as=warning' : '').' --reason="why"');
        } elseif ($excuse->problem !== null) {
            $this->arrow('yellow', 'Excused', 'ignored: '.OutputFormatter::escape($excuse->problem)."  <fg=gray>({$excuse->key} in .env)</>");
        } elseif ($result->status === Status::Excused) {
            $facts = 'a '.($result->was === Status::Fail ? 'failure' : 'warning').' without this'.($excuse->since === null ? '' : ", since {$excuse->since}");
            $details && $this->arrow(Status::Excused->color(), 'Found', "{$result->message}  <fg=gray>({$facts})</>");
        } else {
            $facts = array_filter([
                $excuse->all ? 'for all servers' : null,
                $result->was === $result->status ? null : 'a '.($result->was === Status::Fail ? 'failure' : 'warning').' without this',
                $excuse->since === null ? null : "since {$excuse->since}",
                $excuse->until === null ? null : "until {$excuse->until}",
            ]);
            $this->arrow(Status::Excused->color(), 'Excused', "{$reason}  <fg=gray>(".implode(', ', [...$facts, 'still true?']).')</>');
        }
    }

    private function arrow(string $color, string $label, string $text): void
    {
        $this->line(str_repeat(' ', 14)."<fg={$color}>→ ".str_pad($label, 14)."</>{$text}");
    }
}
