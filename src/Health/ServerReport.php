<?php

namespace PaulBonnette\ServerKit\Health;

use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Ssh\SshError;

final class ServerReport
{
    /**
     * @param  array<string, Result>  $results  check name => result
     * @param  array<string, string>  $categories  check name => category
     */
    public function __construct(
        public readonly Server $server,
        public readonly bool $reachable,
        public readonly ?string $error = null,
        public readonly array $results = [],
        public readonly array $categories = [],
        public readonly float $seconds = 0.0,
        public readonly array $groups = [],   // check name => group (Check::GROUPS)
        public readonly ?SshError $ssh = null,   // why it can't be reached, when ssh said so
    ) {}

    public function count(Status $status): int
    {
        return count(array_filter($this->results, fn (Result $r) => $r->status === $status));
    }

    public function worst(): Status
    {
        if (! $this->reachable) {
            return Status::Fail;
        }
        $worst = Status::Ok;
        foreach ($this->results as $result) {
            if ($result->status->weight() > $worst->weight()) {
                $worst = $result->status;
            }
        }

        return $worst;
    }

    /** @return array<string, Result> */
    public function problems(): array
    {
        return array_filter($this->results, fn (Result $r) => in_array($r->status, [Status::Fail, Status::Warn], true));
    }

    public function toArray(): array
    {
        return [
            'server' => $this->server->name,
            'host' => $this->server->host,
            'type' => $this->server->type,
            'app' => $this->server->app,
            'reachable' => $this->reachable,
            'error' => $this->error,
            'status' => $this->worst()->value,
            'seconds' => round($this->seconds, 2),
            'checks' => array_map(
                fn (Result $r, string $name) => ['check' => $name, 'group' => $this->groups[$name] ?? null, 'category' => $this->categories[$name] ?? null] + $r->toArray(),
                $this->results,
                array_keys($this->results),
            ),
        ];
    }
}
