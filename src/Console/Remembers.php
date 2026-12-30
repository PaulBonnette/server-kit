<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Health\HintLine;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Access;

/** The end of a command that changed who gets in (setup, user): where to look on the day SSH doesn't let you in. */
trait Remembers
{
    /** @param  bool  $oneKey  only one key gets in: say how to add a second one */
    private function remember(Server $server, bool $oneKey): void
    {
        $this->newLine();
        foreach (Access::remember($server, $oneKey) as $what => $why) {
            $this->line('<fg=cyan>i Remember</>    '.HintLine::show($what, $why));
        }
    }
}
