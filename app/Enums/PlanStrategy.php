<?php

namespace App\Enums;

enum PlanStrategy: string
{
    case InPlace = 'in_place';
    case Rotate = 'rotate';
    case Offline = 'offline';

    public function label(): string
    {
        return match ($this) {
            self::InPlace => 'Restore in place',
            self::Rotate => 'Rotate',
            self::Offline => 'Rebuild in place from a local backup',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::InPlace => 'Every group of sites ends up on the machine it lives on today. Sites are parked on a neighbouring Vito server while their own machine is rebuilt, so most sites move twice.',
            self::Offline => 'Every site is saved to this machine, its server is rebuilt and added to Vito, and the sites are restored on it. Sites are offline in between, but DNS stays untouched because the same machine answers on the same IP again. For SpinupWP servers, also where there is no access to DNS.',
            self::Rotate => 'Each emptied machine takes over the sites of the next server. Most sites move only once, but every group ends up on a different machine than today.',
        };
    }

    /**
     * Whether sites stay on their server and come back from a backup on this machine, instead of moving between servers.
     */
    public function restoresFromBackup(): bool
    {
        return $this === self::Offline;
    }
}
