<?php

namespace App\Services\Assistant;

use App\Models\AssistantConversation;
use App\Models\AssistantEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The local Claude Code, driven like the Agent SDK and Herd Studio drive it: JSON lines in and out, every permission
 * prompt sent to this tool (--permission-prompt-tool stdio), which shows it in the browser.
 */
class ClaudeCode implements AssistantClient
{
    public function key(): string
    {
        return 'claude';
    }

    public function name(): string
    {
        return 'Claude Code';
    }

    /**
     * The claude program. Herd's PHP has no PATH, so it is looked for where the installer puts it.
     */
    public function binary(): string
    {
        $configured = (string) config('assistant.clients.claude.binary');

        if ($configured !== '') {
            return $configured;
        }

        $home = Environment::home();

        foreach (["{$home}/.local/bin/claude", '/opt/homebrew/bin/claude', '/usr/local/bin/claude', "{$home}/.claude/local/claude"] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException('Claude Code was not found. Install it (https://claude.com/claude-code) or set ASSISTANT_CLAUDE_BINARY in .env.');
    }

    public function available(): bool
    {
        try {
            $this->binary();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function version(): ?string
    {
        if (! $this->available()) {
            return null;
        }

        $binary = $this->binary();

        // Asked once a day per program: it does not change between two clicks.
        return Cache::remember('assistant.claude.version.'.md5($binary.filemtime($binary)), now()->addDay(), function () use ($binary): ?string {
            $output = (string) @shell_exec(escapeshellarg($binary).' --version 2>/dev/null');

            return preg_match('/\d+\.\d+\.\d+/', $output, $found) === 1 ? $found[0] : null;
        });
    }

    public function models(): array
    {
        return ['' => 'Default of Claude Code', 'opus' => 'Opus', 'sonnet' => 'Sonnet', 'haiku' => 'Haiku'];
    }

    public function command(AssistantConversation $conversation): array
    {
        $model = $conversation->requested_model ?: (string) config('assistant.clients.claude.model');

        return [
            $this->binary(),
            '--print',
            '--input-format', 'stream-json',
            '--output-format', 'stream-json',
            '--verbose',
            '--permission-prompt-tool', 'stdio',
            ...($conversation->session_started ? ['--resume', $conversation->session_id] : ['--session-id', $conversation->session_id]),
            ...($model !== '' ? ['--model', $model] : []),
            // The read-only commands of the mode run without a prompt; "admin:status" and "admin:status --fresh" alike.
            // So does what the user allowed for this conversation in an earlier turn.
            '--allowedTools', ...array_map(fn (string $command): string => "Bash({$command}:*)", Environment::readOnlyCommands()), ...$this->allowedRules($conversation),
            ...collect($conversation->allowed_rules ?? [])->where('type', 'addDirectories')->pluck('directories')->flatten()->flatMap(fn (string $directory): array => ['--add-dir', $directory])->all(),
            '--append-system-prompt', Environment::systemPrompt(),
        ];
    }

    public function environment(): array
    {
        return Environment::variables();
    }

    public function lines(AssistantConversation $conversation, string $message): array
    {
        return [
            ['type' => 'control_request', 'request_id' => (string) Str::uuid(), 'request' => ['subtype' => 'initialize', 'hooks' => null]],
            ['type' => 'user', 'message' => ['role' => 'user', 'content' => $message]],
        ];
    }

    public function read(array $line): array
    {
        switch ($line['type'] ?? null) {
            case 'system':
                return ($line['subtype'] ?? null) === 'init'
                    ? [['session' => true], ...(isset($line['model']) ? [['model' => (string) $line['model']]] : [])]
                    : [];

            case 'assistant':
                $events = [];

                foreach ($line['message']['content'] ?? [] as $block) {
                    match ($block['type'] ?? null) {
                        'text' => trim((string) $block['text']) === '' ? null : $events[] = ['text' => (string) $block['text']],
                        'tool_use' => $events[] = ['tool_use' => ['id' => $block['id'] ?? null, 'name' => $block['name'] ?? 'Tool', 'input' => $block['input'] ?? []]],
                        default => null,
                    };
                }

                return $events;

            case 'user':
                $events = [];

                foreach (is_array($line['message']['content'] ?? null) ? $line['message']['content'] : [] as $block) {
                    if (($block['type'] ?? null) === 'tool_result') {
                        $events[] = ['tool_result' => ['tool_use_id' => $block['tool_use_id'] ?? null, 'content' => self::text($block['content'] ?? ''), 'is_error' => (bool) ($block['is_error'] ?? false)]];
                    }
                }

                return $events;

            case 'control_request':
                $request = $line['request'] ?? [];

                if (($request['subtype'] ?? null) === 'can_use_tool') {
                    return [['permission' => [
                        'request_id' => $line['request_id'],
                        'tool' => $request['display_name'] ?? $request['tool_name'] ?? 'Tool',
                        'input' => $request['input'] ?? [],
                        'description' => $request['description'] ?? null,
                        'blocked_path' => $request['blocked_path'] ?? null,
                        'tool_use_id' => $request['tool_use_id'] ?? null,
                        'suggestions' => $request['permission_suggestions'] ?? [],
                    ]]];
                }

                // Nothing else is offered to Claude Code; it is told so instead of waiting.
                return [['reply' => ['type' => 'control_response', 'response' => ['subtype' => 'error', 'request_id' => $line['request_id'] ?? '', 'error' => 'Not supported here.']]]];

            case 'control_cancel_request':
                return [['cancel' => (string) ($line['request_id'] ?? '')]];

            case 'result':
                return [['result' => [
                    'subtype' => $line['subtype'] ?? null,
                    'is_error' => (bool) ($line['is_error'] ?? false),
                    'duration_ms' => $line['duration_ms'] ?? null,
                    'cost_usd' => $line['total_cost_usd'] ?? null,
                ]]];
        }

        return [];
    }

    public function answer(AssistantEvent $prompt): array
    {
        $input = $prompt->payload['input'] ?? [];

        $response = match ($prompt->status) {
            AssistantEvent::ALLOWED => ['behavior' => 'allow', 'updatedInput' => (object) $input],
            // "For this conversation": the rules Claude Code suggested, kept for the session only and not written into
            // the settings of the project.
            AssistantEvent::ALLOWED_SESSION => ['behavior' => 'allow', 'updatedInput' => (object) $input, 'updatedPermissions' => array_values(array_map(
                fn (array $suggestion): array => [...$suggestion, 'destination' => 'session'],
                array_filter($prompt->payload['suggestions'] ?? [], fn (mixed $s): bool => is_array($s) && in_array($s['type'] ?? '', ['addRules', 'addDirectories'], true)),
            ))],
            default => ['behavior' => 'deny', 'message' => 'The user declined this in the browser. Do not try it another way; ask what they want instead.'],
        };

        return ['type' => 'control_response', 'response' => ['subtype' => 'success', 'request_id' => $prompt->payload['request_id'], 'response' => $response]];
    }

    /**
     * The rules of earlier "for this conversation" answers, written the way --allowedTools takes them: "Bash(git status)".
     *
     * @return list<string>
     */
    private function allowedRules(AssistantConversation $conversation): array
    {
        return collect($conversation->allowed_rules ?? [])->where('type', 'addRules')->pluck('rules')->flatten(1)
            ->map(fn (array $rule): string => isset($rule['ruleContent']) && $rule['ruleContent'] !== '' ? "{$rule['toolName']}({$rule['ruleContent']})" : (string) $rule['toolName'])
            ->unique()->values()->all();
    }

    public function interrupt(): array
    {
        return ['type' => 'control_request', 'request_id' => (string) Str::uuid(), 'request' => ['subtype' => 'interrupt']];
    }

    private static function text(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        return collect(is_array($content) ? $content : [])
            ->map(fn (mixed $part): string => is_array($part) ? (string) ($part['text'] ?? (($part['type'] ?? '') === 'image' ? '[image]' : '')) : (string) $part)
            ->filter()->implode("\n");
    }
}
