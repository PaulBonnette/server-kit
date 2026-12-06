<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\SupportedOs;

class OperatingSystem extends Check
{
    public function name(): string { return 'os'; }

    public function category(): string { return 'system'; }

    public function command(Server $server): ?string
    {
        return '. /etc/os-release; echo "id=$ID"; echo "version=$VERSION_ID"; echo "pretty=$PRETTY_NAME"; echo "arch=$(uname -m)"; echo "kernel=$(uname -r)"';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $os = $output->pairs();
        $label = trim(($os['pretty'] ?? 'unknown').' '.($os['arch'] ?? ''));
        $problem = SupportedOs::problem($os['id'] ?? '', $os['version'] ?? '');

        return $problem === null ? Result::ok($label) : Result::fail("{$label}: needs ".SupportedOs::DESCRIBED);
    }
}
