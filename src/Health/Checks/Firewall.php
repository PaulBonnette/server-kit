<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Firewall\UfwRule;
use PaulBonnette\ServerKit\Firewall\UfwStatus;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Compares `ufw status verbose` with the 'firewall' config, rule by rule.
 */
class Firewall extends Check
{
    public function name(): string { return 'firewall'; }

    public function category(): string { return 'security'; }

    public function command(Server $server): ?string
    {
        return 'if ! command -v ufw >/dev/null; then echo "NO-UFW"; exit 0; fi; asroot ufw status verbose';
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if (str_contains($output->text, 'NO-UFW')) {
            return Result::fail('ufw is not installed');
        }
        if ($output->needsSudo()) {
            return Result::skip('needs root (passwordless sudo for ufw) to read the firewall');
        }

        $status = UfwStatus::parse($output->text);
        if (! $status->active) {
            return Result::fail('firewall (ufw) is not active');
        }

        $policy = FirewallPolicy::fromConfig((array) $server->setting('firewall', []));
        $diff = $policy->compare($status);
        $problems = [];
        $details = [];

        if ($status->defaultIncoming !== $policy->defaultIncoming) {
            $problems[] = Result::fail("default incoming is '{$status->defaultIncoming}' (expected '{$policy->defaultIncoming}')");
        }

        $open = $this->sshOpenToEveryone($server, $status);
        if ($open !== null && ! $server->setting('firewall.ssh_from_anywhere', false)) {
            $problems[] = Result::fail("SSH ({$open->portKey()}) is open to everyone")->withHint(self::sshHint($server));
        }
        if ($policy->allowsSsh($server->port) === false) {
            $problems[] = Result::fail('no one is allowed SSH in the config (the admin source is empty)')->withHint(self::sshHint($server));
        }

        foreach ($diff['unexpected'] as $rule) {
            $text = "{$rule->portKey()} open to {$this->source($rule)}, not in config";
            $details[] = '✗ '.$text;
            $problems[] = $policy->strict ? Result::fail($text) : Result::warn($text);
        }

        foreach ($diff['missing'] as $rule) {
            $text = "{$rule->portKey()} not allowed from {$this->source($rule)}".($rule->comment ? " ({$rule->comment})" : '');
            $details[] = '! '.$text;
            $problems[] = Result::warn($text);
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

    public static function sshHint(Server $server): string
    {
        return 'Allow SSH only from your addresses: SERVER_KIT_SSH_FROM=<your IP> in .env, then: composer server setup --server='.$server->name.' --no-upgrade';
    }

    private function source(UfwRule $rule): string
    {
        return $rule->source === 'any' ? 'ANY' : $rule->source;
    }
}
