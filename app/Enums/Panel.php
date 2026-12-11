<?php

namespace App\Enums;

enum Panel: string
{
    case SpinupWp = 'spinupwp';
    case Forge = 'forge';
    case Wiped = 'wiped';
    case Vito = 'vito';

    /**
     * The panels servers are migrated away from.
     *
     * @return list<self>
     */
    public static function sources(): array
    {
        return [self::SpinupWp, self::Forge];
    }

    public function isSource(): bool
    {
        return in_array($this, self::sources(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::SpinupWp => 'SpinupWP',
            self::Forge => 'Forge',
            self::Wiped => 'Being recycled',
            self::Vito => 'Vito',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::SpinupWp => 'amber',
            self::Forge => 'sky',
            self::Wiped => 'zinc',
            self::Vito => 'emerald',
        };
    }

    /**
     * The column that holds the ID a server or site has in this panel.
     */
    public function idColumn(): ?string
    {
        return match ($this) {
            self::SpinupWp => 'spinupwp_id',
            self::Forge => 'forge_id',
            self::Vito => 'vito_id',
            self::Wiped => null,
        };
    }
}
