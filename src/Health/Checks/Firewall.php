<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Firewall\UfwRule;
use PaulBonnette\ServerKit\Firewall\UfwStatus;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Compares `ufw status verbose` with the 'firewall' config, rule by rule. On a server with a public IPv6 address
 * the firewall must cover IPv6 too: its rules say nothing about that.
 */
class Firewall extends Check
{
    public function name(): string
    {
        return 'firewall';
    }

    public function category(): string
    {
        return 'security';
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server setup --server={$server->name}";
    }

    public function command(Server $server): ?string
    {
        return 'if ! command -v ufw >/dev/null; then echo "NO-UFW"; exit 0; fi; asroot ufw status verbose; '
            .Dns::own6Script()."; echo \"policy6=\$(asroot ip6tables -S INPUT 2>/dev/null | sed -n 's/^-P INPUT //p')\"";
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (str_contains($output->text, 'NO-UFW')) {
            return Result::fail('ufw is not installed')
                ->withHint("Run: composer server setup --server={$server->name}");
        }
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }

        $status = UfwStatus::parse($output->text);
        if (! $status->active) {
            return Result::fail('firewall (ufw) is not active')->withOpen('firewall off');
        }

        return $this->compare($server, $status, $this->ipv6($server, $status, $output))->withOpen(self::openPorts($status->rules));
    }

    /**
     * The ports these firewall rules let in, in port order (`health --list`: the server's own rules;
     * `list`: the ones the config asks for): white when anyone may connect, gray when only the addresses a rule names may (SSH, a Pi's web page).
     */
    public static function openPorts(array $rules): string
    {
        $public = [];
        foreach ($rules as $rule) {
            $port = $rule->port.($rule->proto === 'udp' ? '/udp' : '');
            $public[$port] = ($public[$port] ?? false) || $rule->source === 'any';
        }
        uksort($public, 'strnatcmp');

        return implode(' ', array_map(
            fn (int|string $port, bool $any) => '<fg='.($any ? 'white' : 'gray').">{$port}</>",
            array_keys($public), $public,
        )) ?: '<fg=gray>nothing open</>';
    }

    /** ufw drops what no rule allows; for IPv6 only when it is told to look after that too (IPV6=yes). */
    private function ipv6(Server $server, UfwStatus $status, Output $output): ?Result
    {
        $own = Dns::own6($output->text);
        $policy = $output->pairs()['policy6'] ?? '';
        if ($own === [] || $policy === 'DROP' || $status->defaultIncoming === 'allow') {
            return null;
        }
        if ($policy === '') {
            return Result::warn("the server has a public IPv6 address ({$own[0]}), and whether the firewall covers it could not be read")
                ->withHint("See: composer server run --server={$server->name} -- sudo ip6tables -S INPUT");
        }

        return Result::fail("the firewall doesn't cover IPv6: everything that listens is open at {$own[0]}")
            ->withHint("Run: composer server run --server={$server->name} -- ".escapeshellarg("sudo sed -i 's/^#*IPV6=.*/IPV6=yes/' /etc/default/ufw && sudo ufw reload")
                .'  (closes IPv6, except for what ufw has a rule for)');
    }

    private function compare(Server $server, UfwStatus $status, ?Result $ipv6): Result
    {
        $policy = FirewallPolicy::fromConfig((array) $server->setting('firewall', []));
        $diff = $policy->compare($status);
        $problems = $ipv6 === null ? [] : [$ipv6];
        $details = [];

        if ($status->defaultIncoming !== $policy->defaultIncoming) {
            $problems[] = Result::fail("default incoming is '{$status->defaultIncoming}' (expected '{$policy->defaultIncoming}')");
        }

        // SSH: one problem with one cause, not three ways of saying it.
        $open = $server->setting('firewall.ssh_from_anywhere', false) ? null : $this->sshOpenToEveryone($server, $status);
        if (! $policy->allowsSsh($server->port)) {
            $problems[] = Result::fail('SERVER_KIT_SSH_FROM is not set, so '
                .($open !== null ? 'SSH is open to everyone' : 'no one can SSH in once the firewall rules are applied'))
                ->withHint(self::sshHint($server));
        } elseif ($open !== null) {
            $problems[] = Result::fail("SSH ({$open->portKey()}) is open to everyone")->withHint(self::sshHint($server));
        } elseif (($single = $this->singleSshAddress($server, $policy)) !== null) {
            $problems[] = Result::warn("SSH is allowed only from {$single}: if that IP changes, you're locked out")
                ->withHint('Add a second address or range to SERVER_KIT_SSH_FROM in .env, with a comma between them, then: composer server setup --server='.$server->name.' --no-upgrade');
        }

        foreach ($diff['unexpected'] as $rule) {
            $text = "{$rule->portKey()} open to {$this->source($rule)}, not in config";
            $details[] = '✗ '.$text;
            if ($open === null || $rule->key() !== $open->key()) {
                $problems[] = $policy->strict ? Result::fail($text) : Result::warn($text);
            }
        }

        foreach ($diff['missing'] as $rule) {
            $text = "{$rule->portKey()} not allowed from {$this->source($rule)}".($rule->comment ? " ({$rule->comment})" : '');
            $details[] = '! '.$text;
            // A missing SSH rule already has the SSH hint above: the same command once is enough.
            $problems[] = (string) $rule->port === (string) $server->port ? Result::warn($text) : Result::warn($text)
                ->withHint('Open it (answer yes to the firewall question): composer server setup --server='.$server->name.' --no-upgrade');
        }

        foreach ($diff['matched'] as $rule) {
            $details[] = "✓ {$rule->portKey()} from {$this->source($rule)}";
        }

        if ($problems === []) {
            $ports = array_values(array_unique(array_map(fn (UfwRule $r) => $r->portKey(), $diff['matched'])));

            return Result::ok('active, matches config ('.implode(', ', $ports).')', $details);
        }

        $worst = Result::worst($problems);

        return new Result($worst->status, $worst->message, $details, $worst->hint);
    }

    /** The server's rule that lets anyone reach its SSH port, if there is one. */
    private function sshOpenToEveryone(Server $server, UfwStatus $status): ?UfwRule
    {
        foreach ($status->rules as $rule) {
            [$from, $to] = array_pad(explode(':', $rule->port, 2), 2, null);
            if ($rule->proto === 'tcp' && $rule->source === 'any'
                && $server->port >= (int) $from && $server->port <= (int) ($to ?? $from)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * The one address SSH is allowed from, when there are fewer sources than
     * firewall.ssh_min_sources. A range (a CIDR wider than one address) counts as enough.
     */
    private function singleSshAddress(Server $server, FirewallPolicy $policy): ?string
    {
        $min = (int) $server->setting('firewall.ssh_min_sources', 2);
        $sources = $policy->sshSources($server->port);
        if ($min < 2 || count($sources) !== 1 || $sources[0] === 'any') {
            return null;
        }

        [$ip, $bits] = array_pad(explode('/', $sources[0], 2), 2, null);
        $full = str_contains($ip, ':') ? 128 : 32;

        return $bits === null || (int) $bits === $full ? $ip : null;
    }

    public static function sshHint(Server $server): string
    {
        return 'Allow SSH only from your addresses: composer server setup --server='.$server->name.' --no-upgrade';
    }

    private function source(UfwRule $rule): string
    {
        return $rule->source === 'any' ? 'ANY' : $rule->source;
    }
}
