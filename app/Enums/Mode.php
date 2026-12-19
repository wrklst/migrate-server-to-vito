<?php

namespace App\Enums;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;

/**
 * What the tool is used for. A fresh installation starts in migration mode, to bring servers to Vito; once they are
 * there it is switched to admin mode, where it watches and looks after them through Vito. Nothing of the migration is
 * lost: in admin mode its pages are in the "…" menu.
 */
enum Mode: string
{
    case Migration = 'migration';
    case Admin = 'admin';

    public static function current(): self
    {
        // Before the table exists, as in a fresh checkout, the tool starts where a new user starts.
        if (! Schema::hasTable('settings')) {
            return self::Migration;
        }

        return self::tryFrom((string) Setting::get('mode')) ?? self::Migration;
    }

    public function activate(): void
    {
        Setting::put('mode', $this->value);
    }

    public function label(): string
    {
        return match ($this) {
            self::Migration => 'Migration',
            self::Admin => 'Admin',
        };
    }
}
