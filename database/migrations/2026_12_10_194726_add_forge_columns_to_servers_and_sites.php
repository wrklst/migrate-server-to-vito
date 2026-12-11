<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedBigInteger('forge_id')->nullable()->after('spinupwp_id');
            $table->string('forge_organization')->nullable()->after('forge_id');
        });

        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedBigInteger('forge_id')->nullable()->after('spinupwp_id');
            $table->string('database_name')->nullable()->after('site_user');
        });

        DB::table('migration_steps')->where('type', 'remove_from_spinupwp')->update(['type' => 'remove_from_panel']);
    }

    public function down(): void
    {
        DB::table('migration_steps')->where('type', 'remove_from_panel')->update(['type' => 'remove_from_spinupwp']);

        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['forge_id', 'database_name']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['forge_id', 'forge_organization']);
        });
    }
};
