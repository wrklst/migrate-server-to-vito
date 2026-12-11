<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_plans', function (Blueprint $table) {
            $table->id();
            $table->string('strategy');
            $table->timestamps();
        });

        Schema::create('migration_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('migration_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->unsignedInteger('round');
            $table->string('round_title');
            $table->string('group_key')->index();
            $table->string('group_title');
            $table->string('type');
            $table->string('status')->default('pending')->index();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('source_server_id')->nullable()->constrained('servers')->cascadeOnDelete();
            $table->foreignId('target_server_id')->nullable()->constrained('servers')->cascadeOnDelete();
            $table->string('source_panel')->nullable();
            $table->string('target_panel')->nullable();
            $table->text('meta')->nullable();
            $table->text('output')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['migration_plan_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_steps');
        Schema::dropIfExists('migration_plans');
    }
};
