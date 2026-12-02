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

        return new Result($worst->status, $worst->message, $details);
    }

    private function source(UfwRule $rule): string
    {
        return $rule->source === 'any' ? 'ANY' : $rule->source;
    }
}
