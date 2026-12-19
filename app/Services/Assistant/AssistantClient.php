<?php

namespace App\Services\Assistant;

use App\Models\AssistantConversation;
use App\Models\AssistantEvent;

/**
 * A command line coding agent the assistant page drives: Claude Code today, others like Codex the same way.
 *
 * The runner starts the program for one turn, writes what lines() gives it to its input, and hands every line of its
 * output to read(), which says in neutral terms what happened. Everything specific to one program, its arguments,
 * its protocol and how it is asked and answered, stays in its client.
 *
 * To add a client: implement this interface, register it under a key in config/assistant.php ("clients"), and choose
 * it with ASSISTANT_CLIENT. Its protocol needs JSON lines in both directions and a way to ask before running a tool;
 * Codex offers both with `codex app-server` (JSON-RPC over stdio, with approval requests for commands and edits).
 */
interface AssistantClient
{
    /** The key in config/assistant.php, stored with every conversation. */
    public function key(): string;

    /** The name people know it by, like "Claude Code". */
    public function name(): string;

    /** Whether the program is installed on this machine. */
    public function available(): bool;

    /** Its version, like "2.1.347", or null where it cannot tell. */
    public function version(): ?string;

    /**
     * The models that can be chosen for a new conversation, as value => label. An empty value is the client's own
     * default.
     *
     * @return array<string, string>
     */
    public function models(): array;

    /**
     * The program and its arguments for one turn.
     *
     * @return list<string>
     */
    public function command(AssistantConversation $conversation): array;

    /** @return array<string, string> */
    public function environment(): array;

    /**
     * What is written to the program's input to start the turn with the user's message.
     *
     * @return list<array<string, mixed>>
     */
    public function lines(AssistantConversation $conversation, string $message): array;

    /**
     * What one line of the program's output means, as a list of neutral events:
     * ['session'], ['model' => string], ['text' => string], ['tool_use' => [id, name, input]],
     * ['tool_result' => [tool_use_id, content, is_error]], ['permission' => [request_id, tool, input, description,
     * blocked_path, tool_use_id, suggestions]], ['cancel' => request_id], ['reply' => array] (to write back at once),
     * ['result' => [subtype, is_error, duration_ms, cost_usd]].
     *
     * @param  array<string, mixed>  $line
     * @return list<array<string, mixed>>
     */
    public function read(array $line): array;

    /**
     * What tells the program the user's answer to one of its permission prompts.
     *
     * @return array<string, mixed>
     */
    public function answer(AssistantEvent $prompt): array;

    /**
     * What tells the program to stop the turn.
     *
     * @return array<string, mixed>
     */
    public function interrupt(): array;
}
