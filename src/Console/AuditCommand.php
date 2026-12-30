<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Servers\ServerRepository;

/** The old name of health --security: still works, and says the new one. */
class AuditCommand extends HealthCommand
{
    protected $signature = 'server:audit
        {servers?* : Shortcut for --server (names or tags)}
        {--server=* : Server names or tags, repeatable or comma-separated (default: all)}
        {--tag=* : Only servers with this tag}
        {--group=* : Only checks in this group}
        {--category=* : (now --group)}
        {--check=* : Only these checks, by name}
        {--security : (always on)}
        {--list : One line per server}
        {--status=* : Only checks with these results}
        {--not-status=* : All checks but those with these results}
        {--warn : (now --status=warn,fail)}
        {--details : Detail lines for every check}
        {--json : Print the results as JSON}';

    protected $description = 'Now: composer server health --security';

    protected $hidden = true;

    protected array $categories = ['security', 'patches'];

    protected string $title = 'Security';

    public function handle(ServerRepository $repository, HealthRunner $runner): int
    {
        if (! $this->option('json')) {
            $this->line('<fg=gray>audit is now: composer server health --security</>');
        }

        return parent::handle($repository, $runner);
    }
}
