<?php

use App\Services\Assistant\ClaudeCode;

return [
    // The command line client new conversations use: a key of "clients".
    'client' => env('ASSISTANT_CLIENT', 'claude'),

    // Every client implements App\Services\Assistant\AssistantClient. Codex can be added the same way.
    'clients' => [
        'claude' => [
            'class' => ClaudeCode::class,
            // The claude program; found by itself in the usual places when empty.
            'binary' => env('ASSISTANT_CLAUDE_BINARY', ''),
            // The model when a conversation does not choose one, like "sonnet" or "opus"; Claude Code's own when empty.
            'model' => env('ASSISTANT_CLAUDE_MODEL', ''),
        ],
    ],

    // The command line PHP that runs the runner; Herd's is found by itself when empty.
    'php' => env('ASSISTANT_PHP', ''),

    // How long a turn may run before the runner stops it.
    'turn_timeout_minutes' => (int) env('ASSISTANT_TURN_TIMEOUT', 60),
];
