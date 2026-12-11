<?php

namespace App\Enums;

enum SetupSupport: string
{
    case Automatic = 'automatic';
    case Manual = 'manual';
    case Unsupported = 'unsupported';

    public function label(): string
    {
        return match ($this) {
            self::Automatic => 'Carried over',
            self::Manual => 'Done by hand as a step of the plan',
            self::Unsupported => 'Not carried over yet',
        };
    }
}
