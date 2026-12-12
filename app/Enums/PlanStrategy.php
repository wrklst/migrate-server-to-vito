<?php

namespace App\Enums;

enum PlanStrategy: string
{
    case InPlace = 'in_place';
    case Rotate = 'rotate';
    case Offline = 'offline';
    case OfflineVolume = 'offline_volume';

    public function label(): string
    {
        return match ($this) {
            self::InPlace => 'Restore in place',
            self::Rotate => 'Rotate',
            self::Offline => 'Rebuild in place from a local backup',
            self::OfflineVolume => 'Rebuild in place, data parked on a Hetzner volume',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::InPlace => 'Every group of sites ends up on the machine it lives on today. Sites are parked on a neighbouring Vito server while their own machine is rebuilt, so most sites move twice.',
            self::Offline => 'Every site is saved to this machine, its server is rebuilt and added to Vito, and the sites are restored on it. Sites are offline in between, but DNS stays untouched because the same machine answers on the same IP again. For SpinupWP servers, also where there is no access to DNS.',
            self::OfflineVolume => 'As the rebuild from a local backup, but the last copy of the sites is made onto a Hetzner volume that is attached to the server and survives the rebuild. Nothing travels through this machine while the sites are offline, so the downtime is mostly the rebuild and the installation by Vito. Needs no sudo on the old server. For SpinupWP servers at Hetzner.',
            self::Rotate => 'Each emptied machine takes over the sites of the next server. Most sites move only once, but every group ends up on a different machine than today.',
        };
    }

    /**
     * Whether sites stay on their server and come back from a backup on this machine, instead of moving between servers.
     */
    public function restoresFromBackup(): bool
    {
        return in_array($this, [self::Offline, self::OfflineVolume], true);
    }

    /**
     * Whether the copy the sites are restored from is on a Hetzner volume instead of on this machine.
     */
    public function usesVolume(): bool
    {
        return $this === self::OfflineVolume;
    }
}
