<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Probes;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Files with passwords or keys where others can get them, as one check: served by the website (Exposed, AttackServed),
 * lying in public/ (PublicFiles) or in the app's folder (EnvCopies), or in the project's git, on GitHub (GitSecrets).
 */
class LeakedSecrets extends Check
{
    public function name(): string
    {
        return 'leaked-secrets';
    }

    public function category(): string
    {
        return 'security';
    }

    public function group(): string
    {
        return 'website';
    }

    public function applies(Server $server): bool
    {
        return $this->parts($server) !== [];
    }

    public function advice(Server $server): ?string
    {
        return 'Delete the file where it is named, and change every password and key in it';
    }

    /** @return array<string, Check> */
    private function parts(Server $server): array
    {
        $parts = [
            ...($server->app === 'laravel' ? ['exposed' => new Exposed, 'served' => new AttackServed, 'public' => new PublicFiles] : []),
            'copies' => new EnvCopies,
            'git' => new GitSecrets,
        ];

        return array_filter($parts, fn (Check $part) => $part->applies($server));
    }

    public function command(Server $server): ?string
    {
        $script = '';
        foreach ($this->parts($server) as $name => $part) {
            $command = $part->command($server);
            // Each in a shell of its own: one that stops early (exit) must not stop the next.
            $script .= $command === null ? '' : "echo '@part={$name}'\n(\n{$command}\n) 2>&1\n";
        }

        return $script === '' ? null : $script;
    }

    public function asksAround(): bool
    {
        return true;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        $texts = [];
        $sections = preg_split('/^@part=(\w+)\R/m', $output->text ?? '', -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        for ($i = 1; $i < count($sections); $i += 2) {
            $texts[$sections[$i]] = $sections[$i + 1];
        }

        $found = [];
        $checks = 0;
        foreach ($this->parts($server) as $name => $part) {
            $result = $part->evaluate($server, new Output($texts[$name] ?? ''));
            if ($result->status === Status::Ok) {
                $checks += $name === 'exposed' ? count(Probes::for($server)) : 1;
            } elseif ($result->status !== Status::Skip) {
                $found[] = $result->hint === null ? $result->withHint((string) $part->advice($server)) : $result;
            }
        }
        if ($found !== []) {
            return Result::worst($found);
        }

        return $checks === 0 ? Result::skip('nothing to look at yet (nothing deployed)') : Result::ok("none ({$checks} ".($checks === 1 ? 'check' : 'checks').')');
    }
}
