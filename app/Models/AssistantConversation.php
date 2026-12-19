<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A conversation with the local Claude Code, continued turn by turn with the same session.
 *
 * @property int $id
 * @property string $session_id
 * @property bool $session_started
 * @property string $title
 * @property string $client
 * @property ?string $client_version
 * @property ?string $requested_model
 * @property ?string $model
 * @property string $status idle, running
 * @property ?int $pid
 * @property bool $stop_requested
 * @property ?Carbon $heartbeat_at
 * @property float $cost_usd
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AssistantConversation extends Model
{
    public const string IDLE = 'idle';

    public const string RUNNING = 'running';

    protected $fillable = ['session_id', 'session_started', 'title', 'client', 'client_version', 'requested_model', 'model', 'status', 'pid', 'stop_requested', 'heartbeat_at', 'cost_usd'];

    protected $attributes = ['status' => self::IDLE];

    public static function start(string $firstMessage, string $client = 'claude', ?string $model = null): self
    {
        return static::query()->create([
            'session_id' => (string) Str::uuid(),
            'title' => Str::limit(trim((string) preg_replace('/\s+/', ' ', $firstMessage)), 70),
            'client' => $client,
            'requested_model' => $model ?: null,
        ]);
    }

    /**
     * @return HasMany<AssistantEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(AssistantEvent::class, 'conversation_id');
    }

    public function isRunning(): bool
    {
        return $this->status === self::RUNNING;
    }

    /**
     * A runner that stopped answering, because its process died or the machine slept, no longer counts as running.
     */
    public function isStale(): bool
    {
        if (! $this->isRunning()) {
            return false;
        }

        $alive = $this->pid !== null && function_exists('posix_kill') ? posix_kill($this->pid, 0) : true;

        return ! $alive || ($this->heartbeat_at !== null && $this->heartbeat_at->lt(now()->subMinutes(2)));
    }

    protected function casts(): array
    {
        return [
            'session_started' => 'boolean',
            'stop_requested' => 'boolean',
            'heartbeat_at' => 'datetime',
            'cost_usd' => 'float',
        ];
    }
}
