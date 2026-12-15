<?php

namespace App\Enums;

enum StepType: string
{
    case CreateSite = 'create_site';
    case MoveInPanel = 'move_in_panel';
    case VerifyMove = 'verify_move';
    case CopyData = 'copy_data';
    case ConfigureSite = 'configure_site';
    case VerifySite = 'verify_site';
    case SwitchDns = 'switch_dns';
    case EnableSsl = 'enable_ssl';
    case RemoveOldSite = 'remove_old_site';
    case BackupConfig = 'backup_config';
    case VerifyEmpty = 'verify_empty';
    case Snapshot = 'snapshot';
    case RemoveFromPanel = 'remove_from_panel';
    case RebuildServer = 'rebuild_server';
    case AuthorizeKey = 'authorize_key';
    case AddToVito = 'add_to_vito';
    case WaitVitoReady = 'wait_vito_ready';
    case CaptureSetup = 'capture_setup';
    case BackupSite = 'backup_site';
    case TakeOffline = 'take_offline';
    case FinalBackup = 'final_backup';
    case RestoreSite = 'restore_site';
    case SetupBackups = 'setup_backups';
    case CreateVolume = 'create_volume';
    case DumpDatabases = 'dump_databases';
    case CopyToVolume = 'copy_to_volume';
    case MountVolume = 'mount_volume';
    case RemoveVolume = 'remove_volume';
    case CopyLive = 'copy_live';
    case SyncBack = 'sync_back';
    case ReplicateDatabase = 'replicate_database';
    case SwitchDatabase = 'switch_database';
    case HandOverState = 'hand_over_state';

    public function label(): string
    {
        return match ($this) {
            self::CreateSite => 'Create site and database on the target',
            self::MoveInPanel => 'Move the site with "Move Site" in SpinupWP',
            self::VerifyMove => 'Verify the moved site on the target',
            self::CopyData => 'Copy files and database',
            self::ConfigureSite => 'Set up page cache, Nginx rules, PHP settings and certificate on the target',
            self::VerifySite => 'Verify the site on the target',
            self::SwitchDns => 'Point DNS at the target',
            self::EnableSsl => 'Finish on the target: HTTPS renewal and cron entries',
            self::RemoveOldSite => 'Remove the old copy of the site',
            self::BackupConfig => 'Back up the server configuration',
            self::VerifyEmpty => 'Verify nothing points at the server any more',
            self::Snapshot => 'Take a Hetzner snapshot',
            self::RemoveFromPanel => 'Detach the server from its old panel',
            self::RebuildServer => 'Rebuild the server with a fresh Ubuntu image',
            self::AuthorizeKey => 'Prepare the rebuilt server for Vito (keys, timezone, hostname)',
            self::AddToVito => 'Add the server to Vito',
            self::WaitVitoReady => 'Wait until Vito finished the installation',
            self::CaptureSetup => 'Record the settings of the running site',
            self::BackupSite => 'Save files and database to this machine (rehearsal)',
            self::TakeOffline => 'Take the sites of the server offline',
            self::FinalBackup => 'Save every site to this machine for the last time',
            self::RestoreSite => 'Restore files and database from this machine',
            self::SetupBackups => 'Set up daily backups of every site in Vito',
            self::CreateVolume => 'Create a Hetzner volume and attach it to the server',
            self::DumpDatabases => 'Dump the database of every site on the server',
            self::CopyToVolume => 'Copy sites and configuration to the volume through the rescue system',
            self::MountVolume => 'Attach the volume to the rebuilt server',
            self::RemoveVolume => 'Delete the volume with the copy of the sites',
            self::CopyLive => 'Copy the running site and what it needs to the stand-in server',
            self::SyncBack => 'Bring the site up to date from the stand-in server',
            self::ReplicateDatabase => 'Copy the databases to the other server and let it follow',
            self::SwitchDatabase => 'Let the other server take over the databases',
            self::HandOverState => 'Stop the site on the server it left and hand over its waiting jobs and sessions',
        };
    }

    /**
     * Manual steps are done by a person and only ticked off here.
     */
    public function isManual(): bool
    {
        return in_array($this, [self::MoveInPanel, self::CopyData, self::VerifySite, self::BackupConfig], true);
    }

    /**
     * Steps that destroy data or take a server or its sites offline need a typed confirmation.
     */
    public function isDestructive(): bool
    {
        return in_array($this, [self::RemoveOldSite, self::RemoveFromPanel, self::RebuildServer, self::TakeOffline, self::RemoveVolume], true);
    }

    public function provider(): ?Provider
    {
        return match ($this) {
            self::Snapshot, self::RebuildServer, self::AuthorizeKey, self::CreateVolume, self::CopyToVolume, self::MountVolume, self::RemoveVolume => Provider::Hetzner,
            self::VerifyMove => Provider::SpinupWp,
            self::AddToVito, self::WaitVitoReady => Provider::Vito,
            default => null,
        };
    }
}
