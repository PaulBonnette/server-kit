<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/** The packages SERVER_KIT_n_APT_INSTALL names are installed (a Laravel server or a Python one). */
class AptPackages extends Check
{
    public function name(): string
    {
        return 'apt-packages';
    }

    public function category(): string
    {
        return 'software';
    }

    /** @return list<string> */
    public static function wanted(Server $server): array
    {
        return array_values(array_unique(array_map('strval', [...(array) $server->setting('apt_install', []), ...(array) $server->setting('python.apt_install', [])])));
    }

    public function applies(Server $server): bool
    {
        return self::wanted($server) !== [];
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        $lines = [];
        foreach (self::wanted($server) as $i => $package) {
            $quoted = escapeshellarg($package);
            $lines[] = "v=\$(dpkg-query -W -f='\${Status}|\${Version}' {$quoted} 2>/dev/null); case \"\$v\" in \"install ok installed|\"*) echo \"p{$i}=ok\" ;; *) echo \"p{$i}=missing\" ;; esac";
        }

        return implode("\n", $lines);
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $pairs = $output?->pairs() ?? [];
        $wanted = self::wanted($server);
        $missing = [];
        foreach ($wanted as $i => $package) {
            if (($pairs["p{$i}"] ?? '') !== 'ok') {
                $missing[] = $package;
            }
        }

        return $missing === []
            ? Result::ok(count($wanted).' apt package'.(count($wanted) === 1 ? '' : 's').' installed: '.implode(', ', $wanted))
            : Result::fail('not installed: '.implode(', ', $missing))->withHint($this->advice($server));
    }
}
