<?php

namespace PaulBonnette\ServerKit\Health;

enum Status: string
{
    case Ok = 'ok';
    case Warn = 'warn';
    case Fail = 'fail';
    case Skip = 'skip';

    public function symbol(): string
    {
        return match ($this) {
            self::Ok => '✓',
            self::Warn => '!',
            self::Fail => '✗',
            self::Skip => '–',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Ok => 'green',
            self::Warn => 'yellow',
            self::Fail => 'red',
            self::Skip => 'gray',
        };
    }

    public function weight(): int
    {
        return match ($this) {
            self::Skip => 0,
            self::Ok => 1,
            self::Warn => 2,
            self::Fail => 3,
        };
    }
}
