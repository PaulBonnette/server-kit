<?php

namespace PaulBonnette\ServerKit\Health;

final class Result
{
    /** @param  list<string>  $details  extra lines shown with --details or on problems */
    public function __construct(
        public readonly Status $status,
        public readonly string $message = '',
        public readonly array $details = [],
        public readonly ?string $hint = null,
        public readonly ?string $open = null,   // the firewall check: what the server lets in, in a few words
        public readonly array $env = [],        // .env values that would put it right: KEY => value (fix sets them)
        public readonly array $restart = [],    // units that are down: unit => restart|start (fix runs it)
    ) {}

    /** The same result with a "how to fix it" line. */
    public function withHint(?string $hint): self
    {
        return new self($this->status, $this->message, $this->details, $hint, $this->open, $this->env, $this->restart);
    }

    public function withOpen(?string $open): self
    {
        return new self($this->status, $this->message, $this->details, $this->hint, $open, $this->env, $this->restart);
    }

    /** @param  array<string, string>  $env */
    public function withEnv(array $env): self
    {
        return new self($this->status, $this->message, $this->details, $this->hint, $this->open, $env, $this->restart);
    }

    /** @param  array<string, string>  $restart */
    public function withRestart(array $restart): self
    {
        return new self($this->status, $this->message, $this->details, $this->hint, $this->open, $this->env, $restart);
    }

    public static function ok(string $message = '', array $details = []): self
    {
        return new self(Status::Ok, $message, $details);
    }

    public static function warn(string $message, array $details = []): self
    {
        return new self(Status::Warn, $message, $details);
    }

    public static function fail(string $message, array $details = []): self
    {
        return new self(Status::Fail, $message, $details);
    }

    public static function skip(string $message, array $details = []): self
    {
        return new self(Status::Skip, $message, $details);
    }

    /** Combine several results: worst status wins, messages are joined. */
    public static function worst(array $results, string $okMessage = ''): self
    {
        $worst = null;
        $messages = [];
        $details = [];
        $hints = [];
        $env = [];
        $restart = [];
        foreach ($results as $result) {
            $env = [...$env, ...$result->env];
            $restart = [...$restart, ...$result->restart];
            if ($result->hint !== null && $result->status !== Status::Ok) {
                $hints[] = $result->hint;
            }
            if ($worst === null || $result->status->weight() > $worst->weight()) {
                $worst = $result->status;
            }
            if ($result->status !== Status::Ok && $result->message !== '') {
                $messages[] = $result->message;
            }
            $details = [...$details, ...$result->details];
        }

        if ($worst === null || $worst === Status::Ok) {
            return self::ok($okMessage, $details);
        }

        return new self($worst, implode('; ', $messages), $details, $hints ? implode("\n", array_unique($hints)) : null, null, $env, $restart);
    }

    public function toArray(): array
    {
        return ['status' => $this->status->value, 'message' => $this->message, 'details' => $this->details, 'hint' => $this->hint];
    }
}
