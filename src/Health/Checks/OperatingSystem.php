<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\SupportedOs;
use PaulBonnette\ServerKit\Setup\UserSetup;

class OperatingSystem extends Check
{
    public function name(): string
    {
        return 'os';
    }

    public function category(): string
    {
        return 'system';
    }

    public function advice(Server $server): ?string
    {
        return 'Move to a supported system: make a new server with Ubuntu 26.04 or Debian 13, then run setup and deploy on it';
    }

    public function command(Server $server): ?string
    {
        return '. /etc/os-release; echo "id=$ID"; echo "version=$VERSION_ID"; echo "pretty=$PRETTY_NAME"; echo "arch=$(uname -m)"; echo "packages=$(dpkg --print-architecture 2>/dev/null)"; echo "model=$(tr -d \'\\0\' 2>/dev/null </proc/device-tree/model)"; echo "kernel=$(uname -r)"';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $os = $output->pairs();
        $label = trim(($os['pretty'] ?? 'unknown').' '.($os['arch'] ?? ''));
        $pi = $server->app === 'python' || UserSetup::isPi((string) ($os['model'] ?? ''));
        $problem = SupportedOs::problem($os['id'] ?? '', $os['version'] ?? '', '', $pi, $os['packages'] ?? $os['arch'] ?? '');

        return $problem === null ? Result::ok($label) : Result::fail("{$label}: needs ".($pi ? SupportedOs::PI_DESCRIBED : SupportedOs::DESCRIBED));
    }
}
