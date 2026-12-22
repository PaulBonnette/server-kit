<?php

namespace PaulBonnette\ServerKit\Setup;

use PaulBonnette\ServerKit\Servers\Server;

/**
 * Software recipes: vendor software that isn't in Ubuntu (or that you want newer), picked per server with
 * SERVER_KIT_n_SOFTWARE=name,name and described once under 'software' in config/server-kit.php.
 *
 * A recipe has one source:
 *   'packages' only   Ubuntu's own repository
 *   'apt_repo'        a vendor's signed apt repository (or a list of them): its key is stored for that repository alone
 *   'deb'             one .deb file, pinned to the checksum of the file that was tested
 *   'zip'             one zip file, pinned the same way, unpacked into a folder
 * Nothing is piped into a shell, and a repository without a signature ('trusted=yes') is refused: such
 * a vendor is installed from a pinned file instead.
 *
 * setup installs them (safe to run again; it also upgrades a repository's packages), and the `software`
 * health check looks at each one.
 */
final class Software
{
    /** Where setup notes the checksum of each pinned file it installed. */
    public const STATE = '/var/lib/server-kit/software';

    private const SOURCES = ['apt_repo', 'deb', 'zip'];

    /** @return list<string> names from "ibm-i-odbc, ffmpeg" (or a list) */
    public static function names(mixed $value): array
    {
        $words = is_array($value) ? $value : (preg_split('/[\s,]+/', (string) $value) ?: []);

        return array_values(array_unique(array_filter(array_map(fn ($w) => strtolower(trim((string) $w)), $words))));
    }

    /**
     * The recipes this server uses, by name.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function selected(Server $server): array
    {
        $found = [];
        foreach ((array) $server->setting('software_use', []) as $name) {
            $recipe = $server->setting("software.{$name}");
            if (is_array($recipe)) {
                $found[(string) $name] = $recipe;
            }
        }

        return $found;
    }

    /** @return list<string> PHP extensions the recipes need (php-odbc for ODBC drivers) */
    public static function phpExtensions(array $recipes): array
    {
        $extensions = [];
        foreach ($recipes as $recipe) {
            foreach ((array) ($recipe['php'] ?? []) as $extension) {
                $extensions[] = (string) $extension;
            }
        }

        return array_values(array_unique($extensions));
    }

    /** @return list<string> every package the recipe installs, which health looks for */
    public static function packages(array $recipe): array
    {
        $packages = array_map('strval', (array) ($recipe['packages'] ?? []));
        if (isset($recipe['deb']['package'])) {
            $packages[] = (string) $recipe['deb']['package'];
        }

        return array_values(array_unique($packages));
    }

    /** @return list<array<string, mixed>> the recipe's apt repositories: 'apt_repo' is one, or a list of them */
    public static function repos(array $recipe): array
    {
        $repo = $recipe['apt_repo'] ?? [];

        return isset($repo['line']) ? [$repo] : array_values(array_filter((array) $repo, 'is_array'));
    }

    /** What is wrong with SERVER_KIT_n_SOFTWARE for this server, in plain words, or null. */
    public static function problem(Server $server): ?string
    {
        $names = self::names($server->setting('software_use', []));
        if ($names === []) {
            return null;
        }
        $known = array_keys((array) $server->setting('software', []));
        foreach ($names as $name) {
            if (! in_array($name, $known, true)) {
                return "{$server->name}: '{$name}' in SERVER_KIT_n_SOFTWARE isn't a software recipe. The recipes are: ".implode(', ', $known).". To add your own, put it under 'software' in config/server-kit.php. To drop it: composer server edit {$server->name} --software=".implode(',', array_diff($names, [$name]) ?: ['-']);
            }
            if (($why = self::recipeProblem($name, $server->setting("software.{$name}"))) !== null) {
                return "{$server->name}: the software recipe '{$name}' can't be used: {$why}";
            }
        }

        return null;
    }

    /** Why a recipe can't be used, or null. Everything that reaches a shell is checked here first. */
    public static function recipeProblem(string $name, mixed $recipe): ?string
    {
        if (! preg_match('/^[a-z0-9][a-z0-9-]{0,40}$/', $name)) {
            return "the name '{$name}' may have only lowercase letters, digits and -";
        }
        if (! is_array($recipe)) {
            return 'it is not a list of settings';
        }
        $url = '#^https://[A-Za-z0-9.-]+(:\d+)?/[A-Za-z0-9._~%/:+@=?&,{}-]*$#';
        $word = '/^[a-z0-9][a-z0-9+.-]*$/';
        $path = '#^/[A-Za-z0-9._/*?-]+$#';

        $sources = array_filter(self::SOURCES, fn ($key) => isset($recipe[$key]));
        if (count($sources) > 1) {
            return 'it has more than one source ('.implode(', ', $sources).'): use one of apt_repo, deb or zip';
        }
        if ($sources === [] && (array) ($recipe['packages'] ?? []) === []) {
            return "it installs nothing: give it 'packages', or an apt_repo, deb or zip";
        }
        foreach ((array) ($recipe['packages'] ?? []) as $package) {
            if (! preg_match($word, (string) $package)) {
                return "'{$package}' isn't an apt package name";
            }
        }

        foreach (self::repos($recipe) as $repo) {
            if (! isset($repo['key'], $repo['line']) || ! preg_match($url, (string) $repo['key'])) {
                return "apt_repo needs 'key' (an https address) and 'line'";
            }
            $line = (string) $repo['line'];
            if (preg_match('/trusted=|allow-insecure|allow-downgrade/i', $line)) {
                return "its repository line turns off signature checking ({$line}): server-kit won't use an unsigned repository. Pin the .deb file instead ('deb' => ['url' => ..., 'sha256' => ...])";
            }
            if (! preg_match('#^deb( \[[A-Za-z0-9=,._{}/-]+\])? https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~%/:+@={}-]*)?( [A-Za-z0-9._{}/+-]+)+$#', $line)) {
                return "its repository line isn't 'deb [options] https://host/path suite component': {$line}";
            }
            if (isset($repo['fingerprint']) && ! preg_match('/^[0-9A-Fa-f]{40}$/', (string) $repo['fingerprint'])) {
                return "the key fingerprint must be 40 hex digits (no spaces)";
            }
        }

        foreach (['deb', 'zip'] as $kind) {
            if (! isset($recipe[$kind])) {
                continue;
            }
            $file = (array) $recipe[$kind];
            if (! isset($file['url']) || ! preg_match($url, (string) $file['url'])) {
                return "{$kind} needs a 'url' that is an https address";
            }
            if (! isset($file['sha256']) || ! preg_match('/^[0-9a-f]{64}$/', (string) $file['sha256'])) {
                return "{$kind} needs the 'sha256' of the file you tested (sha256sum FILE: 64 hex digits, lowercase), so that a replaced file is refused";
            }
            if (isset($file['package']) && ! preg_match($word, (string) $file['package'])) {
                return "'{$file['package']}' isn't an apt package name";
            }
        }
        if (isset($recipe['zip']) && ! preg_match($path, (string) ($recipe['zip']['to'] ?? ''))) {
            return "zip needs 'to', the folder to unpack it in (an absolute path)";
        }

        foreach (['arch' => '/^[a-z0-9]+$/', 'os' => '/^[a-z]+$/', 'php' => '/^[a-z0-9_]+$/', 'services' => '/^[A-Za-z0-9@._-]+$/'] as $key => $pattern) {
            foreach ((array) ($recipe[$key] ?? []) as $value) {
                if (! preg_match($pattern, (string) $value)) {
                    return "'{$value}' isn't valid in '{$key}'";
                }
            }
        }
        foreach ((array) ($recipe['env'] ?? []) as $key => $value) {
            if (! preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $key) || ! preg_match('/^[A-Za-z0-9._-]*$/', (string) $value)) {
                return "'env' takes NAME => value, with letters, digits and . _ - only";
            }
        }
        foreach (['touch', 'files'] as $key) {
            foreach ((array) ($key === 'touch' ? ($recipe['touch'] ?? []) : ($recipe['checks']['files'] ?? [])) as $file) {
                if (! preg_match($path, (string) $file)) {
                    return "'{$file}' isn't an absolute path (letters, digits and . _ - / * ? only)";
                }
            }
        }
        if (isset($recipe['ldconfig']) && ! preg_match($path, (string) $recipe['ldconfig'])) {
            return "'ldconfig' must be an absolute path";
        }
        if (isset($recipe['odbc_driver'])) {
            $driver = (array) $recipe['odbc_driver'];
            if (! preg_match('/^[A-Za-z0-9 ._()-]+$/', (string) ($driver['name'] ?? '')) || ! preg_match($path, (string) ($driver['library'] ?? ''))) {
                return "odbc_driver needs a 'name' and the 'library' file";
            }
        }
        foreach ((array) ($recipe['checks']['tcp'] ?? []) as $field => $port) {
            if (! preg_match('/^[a-z][a-z0-9_]*$/', (string) $field) || ! is_int($port) || $port < 1 || $port > 65535) {
                return "checks.tcp takes setting_name => port";
            }
        }
        foreach ((array) ($recipe['checks']['run'] ?? []) as $command => $text) {
            if (! is_string($command) || $command === '' || ! is_string($text) || $text === '') {
                return "checks.run takes 'command' => 'text its output must contain'";
            }
        }
        foreach ((array) ($recipe['after'] ?? []) as $command) {
            if (! is_string($command) || $command === '') {
                return "'after' is a list of commands";
            }
        }

        return null;
    }

    /** "deb [arch=amd64] https://..." with this repository's own keyring as the only key it is checked with. */
    public static function aptLine(string $line, string $keyring): string
    {
        if (! preg_match('/^deb(?: \[([^\]]*)\])? (.+)$/', $line, $m)) {
            return $line;
        }
        $options = array_values(array_filter(preg_split('/\s+/', $m[1] ?? '') ?: [], fn ($o) => $o !== '' && ! str_starts_with($o, 'signed-by=')));
        $options[] = "signed-by={$keyring}";

        return 'deb ['.implode(' ', $options).'] '.$m[2];
    }

    /** The setup script for this server's recipes ('' when it has none). */
    public static function install(Server $server): string
    {
        $recipes = self::selected($server);
        if ($recipes === []) {
            return '';
        }
        $script = Provision::prelude().". /etc/os-release\narch=\$(dpkg --print-architecture)\nasroot install -d -m 755 ".self::STATE."\n";
        foreach ($recipes as $name => $recipe) {
            if (($problem = self::recipeProblem($name, $recipe)) !== null) {
                return Provision::prelude().'echo '.escapeshellarg("error=the software recipe '{$name}' can't be used: {$problem}")."; exit 1\n";
            }
            $script .= self::recipeScript($name, $recipe);
        }

        return $script;
    }

    private static function recipeScript(string $name, array $recipe): string
    {
        $q = 'escapeshellarg';
        $lines = ["", "# --- {$name}"];
        $changed = false;

        if (($arch = (array) ($recipe['arch'] ?? [])) !== []) {
            $lines[] = 'case "$arch" in '.implode('|', $arch).') ;; *) echo "error='.$name.' is built for '.implode(' and ', $arch).' only, and this server is $arch: use another server, or take it out of SERVER_KIT_n_SOFTWARE"; exit 1 ;; esac';
        }
        if (($os = (array) ($recipe['os'] ?? [])) !== []) {
            $lines[] = 'case "$ID" in '.implode('|', $os).') ;; *) echo "error='.$name.' is for '.implode(' and ', $os).' only, and this server runs $ID: use another server, or take it out of SERVER_KIT_n_SOFTWARE"; exit 1 ;; esac';
        }
        foreach ((array) ($recipe['touch'] ?? []) as $file) {
            $lines[] = 'asroot install -d -m 755 '.dirname((string) $file).' && asroot touch '.$file;
        }

        // Signed apt repositories: the key goes to a keyring of its own, which only this repository is checked with.
        foreach (self::repos($recipe) as $i => $repo) {
            $suffix = $i === 0 ? '' : '-'.($i + 1);
            $keyring = "/usr/share/keyrings/server-kit-{$name}{$suffix}.gpg";
            $list = "/etc/apt/sources.list.d/server-kit-{$name}{$suffix}.list";
            $line = self::aptLine((string) $repo['line'], $keyring);
            $fingerprint = isset($repo['fingerprint']) ? strtoupper((string) $repo['fingerprint']) : null;
            $lines[] = 'command -v gpg >/dev/null && command -v curl >/dev/null || apt_get install --no-install-recommends gnupg curl ca-certificates >/dev/null';
            $lines[] = 'sub() { sed -e "s|{codename}|$VERSION_CODENAME|g" -e "s|{release}|$VERSION_ID|g" -e "s|{arch}|$arch|g"; }';
            $lines[] = 'k=$(mktemp); newline=$(printf %s '.$q($line).' | sub)';
            $lines[] = 'if ! curl -fsSL -m 60 -o "$k" "$(printf %s '.$q((string) $repo['key']).' | sub)"; then rm -f "$k"; echo "error='.$name.': couldn\'t download the repository\'s signing key from '.str_replace(['"', '$', '`'], '', (string) $repo['key']).': check that the server can reach it, then run setup again"; exit 1; fi';
            if ($fingerprint !== null) {
                $lines[] = 'if ! gpg --show-keys --with-colons "$k" 2>/dev/null | awk -F: \'/^fpr:/ {print $10}\' | grep -qx '.$fingerprint.'; then rm -f "$k"; echo "error='.$name.': the signing key is not the one pinned in the recipe (fingerprint '.$fingerprint.'). Nothing was installed."; exit 1; fi';
            }
            $lines[] = 'if grep -q "BEGIN PGP" "$k"; then gpg --dearmor < "$k" > "$k.gpg"; else cp "$k" "$k.gpg"; fi';
            $lines[] = 'if ! asroot cmp -s "$k.gpg" '.$keyring.' 2>/dev/null; then asroot install -m 644 "$k.gpg" '.$keyring.'; changed=yes; fi';
            $lines[] = 'if [ "$(cat '.$list.' 2>/dev/null)" != "$newline" ]; then printf "%s\n" "$newline" | asroot tee '.$list.' >/dev/null; changed=yes; fi';
            $lines[] = 'rm -f "$k" "$k.gpg"';
            if ($recipe['auto_update'] ?? false) {
                $host = (string) parse_url(preg_replace('/^deb( \[[^\]]*\])? /', '', (string) $repo['line']) ?: '', PHP_URL_HOST);
                $conf = "/etc/apt/apt.conf.d/52server-kit-{$name}{$suffix}";
                $lines[] = 'printf \'Unattended-Upgrade::Origins-Pattern { "site='.$host.'"; };\n\' | asroot tee '.$conf.' >/dev/null';
            }
            $changed = true;
        }
        if ($changed) {
            $lines[] = 'if [ "${changed:-no}" = yes ]; then apt_get update >/dev/null; fi';
            $lines[] = 'changed=no';
        }

        $env = '';
        foreach ((array) ($recipe['env'] ?? []) as $key => $value) {
            $env .= ' '.$key.'='.$q((string) $value);
        }
        $apt = 'asroot env'.$env.' DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get -y -q -o DPkg::Lock::Timeout=300 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold install --no-install-recommends';
        if (($packages = (array) ($recipe['packages'] ?? [])) !== []) {
            $lines[] = $apt.' '.implode(' ', $packages).' >/dev/null';
        }

        // A pinned file: nothing is installed unless its checksum is the one that was tested.
        foreach (['deb', 'zip'] as $kind) {
            if (! isset($recipe[$kind])) {
                continue;
            }
            $file = (array) $recipe[$kind];
            $sha = (string) $file['sha256'];
            $marker = self::STATE."/{$name}.sha256";
            $lines[] = 'if [ "$(cat '.$marker.' 2>/dev/null)" != '.$sha.' ]; then';
            $lines[] = '  d=$(mktemp -d); chmod 755 "$d"; f="$d/'.$name.'.'.$kind.'"';
            $lines[] = '  if ! curl -fsSL -m 900 -o "$f" '.$q((string) $file['url']).'; then rm -rf "$d"; echo "error='.$name.': couldn\'t download '.str_replace(['"', '$', '`'], '', (string) $file['url']).': check that the server can reach it, then run setup again"; exit 1; fi';
            $lines[] = '  got=$(sha256sum "$f" | cut -d" " -f1)';
            $lines[] = '  if [ "$got" != '.$sha.' ]; then rm -rf "$d"; echo "error='.$name.': the file downloaded is not the one pinned in the recipe (its checksum is $got, the recipe has '.$sha.'). Nothing was installed. If the vendor replaced the file on purpose, check it, then put the new checksum in the recipe"; exit 1; fi';
            if ($kind === 'deb') {
                $lines[] = '  chmod 644 "$f"; '.$apt.' "$f" >/dev/null';
            } else {
                $lines[] = '  command -v unzip >/dev/null || apt_get install --no-install-recommends unzip >/dev/null';
                $lines[] = '  asroot install -d -m 755 '.$file['to'].' && asroot unzip -oq "$f" -d '.$file['to'];
            }
            $lines[] = '  rm -rf "$d"';
            foreach ((array) ($recipe['after'] ?? []) as $command) {
                $lines[] = '  asroot sh -c '.$q((string) $command);
            }
            $lines[] = '  printf "%s\n" '.$sha.' | asroot tee '.$marker.' >/dev/null';
            $lines[] = 'fi';
        }
        if (! isset($recipe['deb']) && ! isset($recipe['zip'])) {
            foreach ((array) ($recipe['after'] ?? []) as $command) {
                $lines[] = 'asroot sh -c '.$q((string) $command);
            }
        }

        if (isset($recipe['ldconfig'])) {
            $lines[] = 'ls -d '.$recipe['ldconfig'].' 2>/dev/null | asroot tee /etc/ld.so.conf.d/server-kit-'.$name.'.conf >/dev/null; asroot ldconfig';
        }
        if (isset($recipe['odbc_driver'])) {
            $driver = (array) $recipe['odbc_driver'];
            $text = "[{$driver['name']}]\nDescription={$driver['name']}\nDriver={$driver['library']}\n".(isset($driver['setup']) ? "Setup={$driver['setup']}\n" : '')."Threading=2\nDontDLClose=1\nUsageCount=1\n";
            $lines[] = 'if ! odbcinst -q -d 2>/dev/null | grep -qxF '.$q("[{$driver['name']}]").'; then o=$(mktemp); printf %s '.$q($text).' > "$o"; asroot odbcinst -i -d -f "$o" >/dev/null; rm -f "$o"; echo "step='.$name.': ODBC driver registered"; fi';
        }
        foreach ((array) ($recipe['services'] ?? []) as $service) {
            $lines[] = 'asroot systemctl enable --now '.$service.' >/dev/null 2>&1 || echo "step=! '.$name.': couldn\'t start '.$service.' (see: sudo journalctl -u '.$service.' -n 30)"';
        }
        $lines[] = 'echo "step='.$name.' installed"';

        return implode("\n", $lines)."\n";
    }
}
