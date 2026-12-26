<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Software as Recipes;

/**
 * The software recipes a server has (SERVER_KIT_n_SOFTWARE), one by one: its packages are installed, a
 * pinned file is the one the recipe names, the files and commands the recipe says are there work, its
 * services run, the addresses it needs can be reached from the server, and the vendor's repository
 * has nothing newer.
 */
class Software extends Check
{
    public function name(): string
    {
        return 'software';
    }

    public function category(): string
    {
        return 'software';
    }

    public function applies(Server $server): bool
    {
        return Recipes::selected($server) !== [];
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        $q = 'escapeshellarg';
        $lines = [];
        foreach (array_values(Recipes::selected($server)) as $i => $recipe) {
            $r = "r{$i}";
            $name = array_keys(Recipes::selected($server))[$i];
            foreach (Recipes::packages($recipe) as $j => $package) {
                $lines[] = "v=\$(dpkg-query -W -f='\${Status}|\${Version}' ".$q($package)." 2>/dev/null); case \"\$v\" in \"install ok installed|\"*) echo \"{$r}.pkg{$j}=\${v#*|}\" ;; *) echo \"{$r}.pkg{$j}=missing\" ;; esac";
                if (Recipes::repos($recipe) !== []) {
                    $lines[] = "echo \"{$r}.new{$j}=\$(apt-cache policy ".$q($package)." 2>/dev/null | awk '/Candidate:/ {print \$2}')\"";
                }
            }
            if (isset($recipe['deb']) || isset($recipe['zip'])) {
                $lines[] = "echo \"{$r}.pin=\$(cat ".Recipes::STATE."/{$name}.sha256 2>/dev/null)\"";
            }
            foreach (array_values((array) ($recipe['checks']['files'] ?? [])) as $j => $file) {
                $lines[] = "ls -d {$file} >/dev/null 2>&1 && echo \"{$r}.file{$j}=yes\" || echo \"{$r}.file{$j}=no\"";
            }
            foreach (array_keys((array) ($recipe['checks']['run'] ?? [])) as $j => $command) {
                $text = $recipe['checks']['run'][$command];
                $lines[] = 'out=$(timeout 20 sh -c '.$q($command)." 2>&1 | head -c 4000 || true); if printf '%s' \"\$out\" | grep -qF -- ".$q($text)."; then echo \"{$r}.run{$j}=yes\"; else echo \"{$r}.run{$j}=no\"; fi";
            }
            foreach (array_values((array) ($recipe['checks']['tcp'] ?? [])) as $j => $port) {
                $host = $this->tcpHost($server, array_keys((array) $recipe['checks']['tcp'])[$j]);
                if ($host !== null) {
                    $lines[] = 'if timeout 5 bash -c '.$q("</dev/tcp/{$host}/{$port}")." 2>/dev/null; then echo \"{$r}.tcp{$j}=yes\"; else echo \"{$r}.tcp{$j}=no\"; fi";
                }
            }
            foreach (array_values((array) ($recipe['services'] ?? [])) as $j => $service) {
                $lines[] = "echo \"{$r}.svc{$j}=\$(systemctl is-active ".$q($service).' 2>/dev/null)"';
            }
        }

        return implode("\n", $lines);
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $p = $output->pairs();
        $results = [];
        $ok = [];
        $hint = "Run: composer server setup --server={$server->name}";

        foreach (array_values(Recipes::selected($server)) as $i => $recipe) {
            $name = array_keys(Recipes::selected($server))[$i];
            $r = "r{$i}";
            $mine = [];
            $version = null;

            foreach (Recipes::packages($recipe) as $j => $package) {
                $have = (string) ($p["{$r}.pkg{$j}"] ?? 'missing');
                if ($have === 'missing') {
                    $mine[] = Result::fail("{$name}: {$package} is not installed")->withHint($hint);

                    continue;
                }
                $version ??= $have;
                $new = (string) ($p["{$r}.new{$j}"] ?? '');
                if ($new !== '' && $new !== '(none)' && $new !== $have) {
                    $mine[] = Result::warn("{$name}: {$package} {$have} has a newer version, {$new}, in the vendor's repository")->withHint($hint);
                }
            }

            foreach (['deb', 'zip'] as $kind) {
                if (isset($recipe[$kind])) {
                    $pin = (string) ($p["{$r}.pin"] ?? '');
                    if ($pin === '') {
                        $mine[] = Result::fail("{$name}: the pinned {$kind} file was never installed")->withHint($hint);
                    } elseif ($pin !== $recipe[$kind]['sha256']) {
                        $mine[] = Result::warn("{$name}: the recipe now pins a different file than the one installed")->withHint($hint);
                    }
                }
            }
            foreach (array_values((array) ($recipe['checks']['files'] ?? [])) as $j => $file) {
                if (($p["{$r}.file{$j}"] ?? 'no') !== 'yes') {
                    $mine[] = Result::fail("{$name}: {$file} is missing")->withHint($hint);
                }
            }
            foreach (array_keys((array) ($recipe['checks']['run'] ?? [])) as $j => $command) {
                if (($p["{$r}.run{$j}"] ?? 'no') !== 'yes') {
                    $mine[] = Result::fail("{$name}: `{$command}` doesn't show \"{$recipe['checks']['run'][$command]}\"")->withHint($hint);
                }
            }
            foreach (array_keys((array) ($recipe['checks']['tcp'] ?? [])) as $j => $field) {
                $host = $this->tcpHost($server, $field);
                if ($host !== null && ($p["{$r}.tcp{$j}"] ?? 'no') !== 'yes') {
                    $mine[] = Result::fail("{$name}: the server can't reach {$host}:{$recipe['checks']['tcp'][$field]}")
                        ->withHint('From the server, nothing answers on that address and port: check the address in .env, and any firewall between them.');
                }
            }
            foreach (array_values((array) ($recipe['services'] ?? [])) as $j => $service) {
                if (($p["{$r}.svc{$j}"] ?? '') !== 'active') {
                    $mine[] = Result::fail("{$name}: {$service} isn't running (".(($p["{$r}.svc{$j}"] ?? '') ?: 'unknown').')')
                        ->withHint("Why: composer server run --server={$server->name} -- sudo journalctl -u {$service} -n 30");
                }
            }

            if ($mine === []) {
                $ok[] = $name.($version !== null ? " {$version}" : '');
            }
            array_push($results, ...$mine);
        }

        return Result::worst($results, implode(', ', $ok));
    }

    /** The address a tcp check goes to: the server's own setting of that name (SERVER_KIT_n_IBMI_HOST), or null when it has none. */
    private function tcpHost(Server $server, string $field): ?string
    {
        $host = trim((string) $server->setting("software_env.{$field}", ''));

        return preg_match('/^[A-Za-z0-9.-]+$/', $host) ? $host : null;
    }
}
