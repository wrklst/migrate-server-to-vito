<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedBigInteger('vito_project_id')->nullable()->after('vito_id');
        });

        Schema::table('migration_plans', function (Blueprint $table) {
            $table->unsignedBigInteger('vito_project_id')->nullable()->after('strategy');
            $table->string('vito_project_name')->nullable()->after('vito_project_id');
        });
    }

    public function down(): void
    {
        Schema::table('migration_plans', function (Blueprint $table) {
            $table->dropColumn(['vito_project_id', 'vito_project_name']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('vito_project_id');
        });
    }
};
