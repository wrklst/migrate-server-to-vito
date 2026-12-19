<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something that happened in a conversation: the user's message, Claude's text, a tool it used and what came back, a
 * permission prompt, the end of a turn or an error.
 *
 * @property int $id
 * @property int $conversation_id
 * @property string $kind user, text, tool_use, tool_result, permission, result, error
 * @property array<string, mixed> $payload
 * @property ?string $status
 * @property bool $answer_sent
 */
class AssistantEvent extends Model
{
    public const string PENDING = 'pending';

    public const string ALLOWED = 'allowed';

    public const string ALLOWED_SESSION = 'allowed_session';

    public const string DENIED = 'denied';

    public const string CANCELLED = 'cancelled';

    protected $fillable = ['conversation_id', 'kind', 'payload', 'status', 'answer_sent'];

    /**
     * @return BelongsTo<AssistantConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'conversation_id');
    }

    public function isPendingPermission(): bool
    {
        return $this->kind === 'permission' && $this->status === self::PENDING;
    }

    protected function casts(): array
    {
        return ['payload' => 'array', 'answer_sent' => 'boolean'];
    }
}
