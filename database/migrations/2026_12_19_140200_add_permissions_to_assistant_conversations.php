<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How a conversation asks: every time, or by itself for all but risky actions. And the rules the user allowed for
     * the whole conversation, which every turn hands to the program again.
     */
    public function up(): void
    {
        Schema::table('assistant_conversations', function (Blueprint $table) {
            $table->string('permission_mode')->default('ask')->after('model');
            $table->json('allowed_rules')->nullable()->after('permission_mode');
        });
    }

    public function down(): void
    {
        Schema::table('assistant_conversations', function (Blueprint $table) {
            $table->dropColumn(['permission_mode', 'allowed_rules']);
        });
    }
};
