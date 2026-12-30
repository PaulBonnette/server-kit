<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\FileSearch;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Software as Recipes;

/**
 * Where the server gets its software. A package's scripts run as root, and updates install at night by themselves, so
 * whoever controls a source can become root: each must be signed, and one somebody meant to add.
 */
class PackageSources extends Check
{
    /** Whose a source is, by the end of its address. A PPA is anyone's, so launchpad is not Ubuntu here. */
    private const OWNERS = [
        'ubuntu.com' => 'Ubuntu', 'debian.org' => 'Debian', 'raspberrypi.com' => 'Raspberry Pi', 'raspberrypi.org' => 'Raspberry Pi',
        'repos.insights.digitalocean.com' => 'DigitalOcean', 'repos-droplet.digitalocean.com' => 'DigitalOcean',
    ];

    /** A mirror anywhere is still theirs when only their key is accepted. */
    private const KEYS = ['ubuntu-archive-' => 'Ubuntu', 'debian-archive-' => 'Debian', 'raspberrypi-archive-' => 'Raspberry Pi'];

    /** What switches the signature off, for one source. */
    private const UNSIGNED = ['trusted', 'allow-insecure', 'allow-weak', 'allow-downgrade-to-insecure'];

    public function name(): string
    {
        return 'package-sources';
    }

    public function category(): string
    {
        return 'patches';
    }

    public function advice(Server $server): ?string
    {
        return "See: composer server run --server={$server->name} -- sudo apt-cache policy";
    }

    public function command(Server $server): ?string
    {
        return <<<'SH'
        if ! command -v apt-get >/dev/null; then echo "no-apt=yes"; exit 0; fi
        asroot bash -s <<'ROOT'
        echo "read=yes"
        shopt -s nullglob
        for f in /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources; do
          [ -f "$f" ] || continue
          echo "file=$f"
          sed 's#//[^/@ ]*@#//#g; s/^/line=/' "$f"   # an address can hold a password
          echo   # the last line may not end
        done
        apt-get indextargets --format 'checked=$(TRUSTED) $(SITE)' 'Created-By: Packages' 2>/dev/null | sort -u
        apt-config dump 2>/dev/null | grep -E '^(APT::Get::AllowUnauthenticated|Acquire::Allow(InsecureRepositories|WeakRepositories|DowngradeToInsecureRepositories)) ' | sed 's/^/apt=/'
        for k in /etc/apt/trusted.gpg /etc/apt/trusted.gpg.d/*.gpg /etc/apt/trusted.gpg.d/*.asc; do [ -s "$k" ] && echo "every=$k"; done
        keys=$(cat /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources 2>/dev/null | grep -v '^ *#' | grep -oiE 'signed-by[=:] */[^] ]+' | sed 's/^[^/]*//' | tr ',' '\n' | sort -u)
        find -L /etc/apt $keys \( ! -user root -o -perm -0002 -o \( -perm -0020 ! -group root \) \) ! -type l -printf 'open=%p\n' 2>/dev/null | sort -u | head -20
        ROOT
        SH;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }
        $lines = [];
        $files = [];
        $file = '';
        foreach ($output->lines() as $line) {
            [$key, $value] = explode('=', $line, 2) + [1 => ''];
            $value = (string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '?', $value);
            if ($key === 'file') {
                $file = $value;
                $files[$file] = [];
            } elseif ($key === 'line') {
                $files[$file][] = $value;
            } else {
                $lines[$key][] = $value;
            }
        }
        if (isset($lines['no-apt'])) {
            return Result::skip('no apt on this server');
        }
        $sources = [];
        foreach ($files as $path => $text) {
            $sources = [...$sources, ...(str_ends_with((string) $path, '.sources') ? self::stanzas((string) $path, $text) : self::oneLiners((string) $path, $text))];
        }
        if (! isset($lines['read']) || $sources === []) {
            return Result::warn('could not read where software comes from', array_slice($output->lines(), 0, 3));
        }

        $run = "composer server run --server={$server->name} -- ";
        $unchecked = [];
        foreach ($lines['checked'] ?? [] as $line) {
            [$trusted, $site] = explode(' ', $line, 2) + [1 => ''];
            if ($trusted === 'no') {
                $unchecked[] = self::host($site);
            }
        }
        $known = $this->known($server);
        $results = $owners = $names = $seen = [];
        foreach ($sources as $source) {
            $name = $source['name'];
            $names[$name] = true;
            $owner = self::owner($source) ?? (in_array($name, $known, true) ? $name : null);
            $unsigned = $source['unsigned'] || in_array(self::host($source['uri']), $unchecked, true);
            if ($owner !== null) {
                $owners[$owner] = true;
            }
            if (($owner !== null && ! $unsigned) || isset($seen["{$name} {$source['file']} ".(int) $unsigned])) {
                continue;
            }
            $seen["{$name} {$source['file']} ".(int) $unsigned] = true;
            $hint = "See what adds it: {$run}".escapeshellarg('ls -lc '.FileSearch::path($source['file']).'; cat '.FileSearch::path($source['file']))."\n"
                .self::off($run, $source, $sources);
            $results[] = $unsigned
                ? Result::fail("{$name} may install software as root, and its signature is not checked")->withHint($hint)
                : Result::warn("{$name} may install software as root, and is not a source server-kit knows")->withHint("{$hint}  (yours? Add it to security.package_sources instead)");
        }

        $loose = [];
        foreach ($lines['apt'] ?? [] as $line) {
            if (preg_match('/^(\S+) "([^"]*)";$/', $line, $m) === 1 && self::yes($m[2])) {
                $loose[] = $m[1];
            }
        }
        if ($loose !== []) {
            $right = implode(' ', array_map(fn ($name) => "{$name} \"false\";", $loose));
            $results[] = Result::fail('apt accepts packages that are not signed ('.implode(', ', $loose).')')
                ->withHint("See where: {$run}sudo grep -rn Allow /etc/apt\nRun: {$run}".escapeshellarg("echo '{$right}' | sudo tee /etc/apt/apt.conf.d/zz-server-kit-signed"));
        }
        if (($open = $lines['open'] ?? []) !== []) {
            $paths = implode(' ', array_map(FileSearch::path(...), $open));
            $results[] = Result::fail($open[0].(count($open) > 1 ? ' and '.(count($open) - 1).' more' : '').': others can change where software comes from', count($open) > 1 ? $open : [])
                ->withHint("Run: {$run}".escapeshellarg("sudo chown root:root {$paths} && sudo chmod go-w {$paths}"));
        }
        foreach ($lines['every'] ?? [] as $key) {
            if (preg_match('/^(ubuntu-keyring-|debian-archive-|raspberrypi-)/', basename($key)) !== 1) {
                $results[] = Result::warn("{$key} is trusted for every source, not only its own")
                    ->withHint("See whose it is: {$run}gpg --show-keys ".FileSearch::path($key)."\nRun: {$run}sudo mv ".FileSearch::path($key).' /usr/share/keyrings/  (then add signed-by=/usr/share/keyrings/'.basename($key).' to its source)');
            }
        }

        return Result::worst($results, count($names).', all signed and known: '.implode(', ', array_keys($owners)));
    }

    /**
     * Those of the software server-kit installs here, and your own.
     *
     * @return list<string>
     */
    private function known(Server $server): array
    {
        $known = array_map(strval(...), array_values((array) $server->setting('security.package_sources', [])));
        foreach (Recipes::selected($server) as $recipe) {
            foreach (Recipes::repos($recipe) as $repo) {
                foreach (self::oneLiners('', [(string) $repo['line']]) as $source) {
                    $known[] = $source['name'];
                }
            }
        }

        return $known;
    }

    /** @param  array{file: string, uri: string, name: string, signed: string, unsigned: bool}  $source */
    private static function owner(array $source): ?string
    {
        foreach (self::KEYS as $start => $owner) {
            if (preg_match('#^/usr/share/keyrings/'.$start.'[\w.-]+$#', $source['signed']) === 1) {
                return $owner;
            }
        }
        $host = self::host($source['uri']);
        foreach (self::OWNERS as $end => $owner) {
            if ($host === $end || str_ends_with($host, ".{$end}")) {
                return $owner;
            }
        }

        return null;
    }

    /**
     * Turns a source off and removes no software. apt passes over a file that ends in .disabled.
     *
     * @param  array{file: string, uri: string, name: string, signed: string, unsigned: bool}  $source
     * @param  list<array{file: string, uri: string, name: string, signed: string, unsigned: bool}>  $all
     */
    private static function off(string $run, array $source, array $all): string
    {
        $file = FileSearch::path($source['file']);
        $others = array_filter($all, fn ($other) => $other['file'] === $source['file'] && $other['name'] !== $source['name']);
        if ($others === [] && $source['file'] !== '/etc/apt/sources.list') {
            return "Run: {$run}sudo mv {$file} {$file}.disabled";
        }
        if (str_ends_with($source['file'], '.sources')) {   // other sources share the file
            return "Turn it off: add the line \"Enabled: no\" to its part of {$source['file']}";
        }

        return "Run: {$run}".escapeshellarg('sudo sed -i '.escapeshellarg('\\|'.preg_quote($source['uri'], '|').'|s/^/# /').' '.$file);
    }

    /**
     * deb [arch=amd64 signed-by=/a/key.gpg] https://host/path suite component
     *
     * @param  list<string>  $lines
     * @return list<array{file: string, uri: string, name: string, signed: string, unsigned: bool}>
     */
    private static function oneLiners(string $file, array $lines): array
    {
        $sources = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*deb\s+(?:\[([^\]]*)\]\s*)?(cdrom:\[[^\]]*\]\S*|\S+)/', $line, $m) === 1) {
                $options = [];
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $option) {
                    [$key, $value] = explode('=', $option, 2) + [1 => ''];
                    $options[strtolower($key)] = $value;
                }
                $sources[] = self::source($file, $m[2], $options);
            }
        }

        return $sources;
    }

    /**
     * The newer format: "Types: deb", "URIs: ...", with an empty line between two sources.
     *
     * @param  list<string>  $lines
     * @return list<array{file: string, uri: string, name: string, signed: string, unsigned: bool}>
     */
    private static function stanzas(string $file, array $lines): array
    {
        $sources = $fields = [];
        $last = '';
        foreach ([...$lines, ''] as $line) {
            if (str_starts_with($line, '#')) {
                continue;
            }
            if (trim($line) !== '') {
                if (preg_match('/^([\w-]+)\s*:\s*(.*)$/', $line, $m) === 1) {
                    $last = strtolower($m[1]);
                    $fields[$last] = trim($m[2]);
                } elseif ($last !== '') {
                    $fields[$last] = trim("{$fields[$last]} ".trim($line));
                }

                continue;
            }
            if (in_array('deb', preg_split('/\s+/', $fields['types'] ?? '') ?: [], true) && ! in_array(strtolower($fields['enabled'] ?? 'yes'), ['no', 'false', 'without', 'off', 'disable', '0'], true)) {
                foreach (preg_split('/\s+/', $fields['uris'] ?? '', flags: PREG_SPLIT_NO_EMPTY) ?: [] as $uri) {
                    $sources[] = self::source($file, $uri, $fields);
                }
            }
            $fields = [];
            $last = '';
        }

        return $sources;
    }

    /**
     * @param  array<string, string>  $options
     * @return array{file: string, uri: string, name: string, signed: string, unsigned: bool}
     */
    private static function source(string $file, string $uri, array $options): array
    {
        $host = self::host($uri);
        // Many people's sources share this address: it takes their name to tell them apart.
        $name = preg_match('#^(ppa\.launchpad(?:content)?\.net)/([^/]+/[^/]+)#', (string) preg_replace('#^[\w+]+://#', '', $uri), $m) === 1 ? "{$m[1]}/{$m[2]}" : $host;

        return [
            'file' => $file, 'uri' => $uri, 'name' => $name, 'signed' => $options['signed-by'] ?? '',
            'unsigned' => array_filter(self::UNSIGNED, fn ($option) => self::yes($options[$option] ?? '')) !== [],
        ];
    }

    /** The host of an address, or all of it when it has none (a folder, a CD). */
    private static function host(string $uri): string
    {
        return preg_match('#^[\w+]+://([^/:\s]+)#', $uri, $m) === 1 ? strtolower($m[1]) : $uri;
    }

    /** As apt reads it. */
    private static function yes(string $value): bool
    {
        return in_array(strtolower($value), ['yes', 'true', 'with', 'on', 'enable', '1'], true);
    }
}
