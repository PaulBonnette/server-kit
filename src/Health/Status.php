<?php

namespace PaulBonnette\ServerKit\Health;

enum Status: string
{
    case Ok = 'ok';
    case Warn = 'warn';
    case Fail = 'fail';
    case Skip = 'skip';
    case Excused = 'excused';   // doesn't pass, but the admin said why that is all right (Excuse): no problem, always shown

    public function symbol(): string
    {
        return match ($this) {
            self::Ok => '✓',
            self::Warn => '!',
            self::Fail => '✗',
            self::Skip => '–',
            self::Excused => '✓',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Ok => 'green',
            self::Warn => 'yellow',
            self::Fail => 'red',
            self::Skip => 'gray',
            self::Excused => 'magenta',   // only for excuses, everywhere: take it from here
        };
    }

    public function weight(): int
    {
        return match ($this) {
            self::Skip => 0,
            self::Ok, self::Excused => 1,
            self::Warn => 2,
            self::Fail => 3,
        };
    }
}
