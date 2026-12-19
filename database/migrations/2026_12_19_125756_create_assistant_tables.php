<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conversations with the local Claude Code, and what happened in them: messages, tool calls, their results and the
     * permission prompts the user answers in the browser.
     */
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->id();
            // The session of Claude Code the conversation continues with --resume.
            $table->uuid('session_id')->unique();
            $table->boolean('session_started')->default(false);
            $table->string('title');
            // Which command line client runs it (claude, later others), its version, the model asked for and the
            // model the client reported it uses.
            $table->string('client')->default('claude');
            $table->string('client_version')->nullable();
            $table->string('requested_model')->nullable();
            $table->string('model')->nullable();
            $table->string('status')->default('idle');
            $table->unsignedInteger('pid')->nullable();
            $table->boolean('stop_requested')->default(false);
            $table->timestamp('heartbeat_at')->nullable();
            $table->decimal('cost_usd', 10, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('assistant_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('assistant_conversations')->cascadeOnDelete();
            $table->string('kind');
            $table->json('payload');
            // For a permission prompt: pending, then allowed, allowed_session or denied, then sent once Claude Code has
            // the answer; cancelled when Claude Code no longer waits for it.
            $table->string('status')->nullable();
            $table->boolean('answer_sent')->default(false);
            $table->timestamps();
            $table->index(['conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_events');
        Schema::dropIfExists('assistant_conversations');
    }
};
