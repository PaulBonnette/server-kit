<?php

namespace PaulBonnette\ServerKit\Firewall;

/** One allowed (port, protocol, source) combination. */
final class UfwRule
{
    public function __construct(
        public readonly string $port,    // '22' or '6001:6002'
        public readonly string $proto,   // 'tcp' or 'udp'
        public readonly string $source,  // 'any', an IP, or a CIDR range
        public readonly string $comment = '',
    ) {}

    public function key(): string
    {
        return "{$this->port}/{$this->proto} from {$this->source}";
    }

    public function portKey(): string
    {
        return "{$this->port}/{$this->proto}";
    }
}
