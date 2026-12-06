<?php

namespace PaulBonnette\ServerKit\Console;

class AuditCommand extends HealthCommand
{
    protected $signature = 'server:audit
        {servers?* : Shortcut for --server (names or tags)}
        {--server=* : Server names or tags, repeatable or comma-separated (default: all)}
        {--tag=* : Only servers with this tag}
        {--category=* : (ignored: audit always runs the security and patch checks)}
        {--check=* : Only these checks, by name}
        {--list : One line per server: how many checks passed, warned and failed (with --warn: only servers with problems)}
        {--warn : Only warnings and failures (every server still gets its summary line)}
        {--details : Detail lines for every check, not only for failures}
        {--json : Print the results as JSON}';

    protected $description = 'Check servers against the security standard: firewall rules, SSH, fail2ban, automatic updates, pending patches';

    protected array $categories = ['security', 'patches'];

    protected string $title = 'Security audit';
}
