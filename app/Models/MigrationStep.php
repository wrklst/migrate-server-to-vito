<?php

namespace App\Models;

use App\Enums\Panel;
use App\Enums\StepStatus;
use App\Enums\StepType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'migration_plan_id', 'position', 'round', 'round_title', 'group_key', 'group_title', 'type', 'status', 'site_id',
    'source_server_id', 'target_server_id', 'source_panel', 'target_panel', 'meta', 'output', 'completed_at',
])]
class MigrationStep extends Model
{
    /**
     * @return BelongsTo<MigrationPlan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(MigrationPlan::class, 'migration_plan_id');
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function sourceServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'source_server_id');
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function targetServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'target_server_id');
    }

    /**
     * The step of another type within the same group, such as the "create site" step of a site move.
     */
    public function sibling(StepType $type): ?self
    {
        return self::query()->where('group_key', $this->group_key)->where('type', $type)->first();
    }

    /**
     * The earlier steps of the group that still have to be finished before this one may run.
     */
    public function blockedBy(): ?self
    {
        return self::query()
            ->where('group_key', $this->group_key)
            ->where('position', '<', $this->position)
            ->whereNotIn('status', [StepStatus::Done, StepStatus::Skipped])
            ->orderBy('position')
            ->first();
    }

    public function metaValue(string $key, mixed $default = null): mixed
    {
        return $this->meta[$key] ?? $default;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function mergeMeta(array $values): void
    {
        $this->meta = [...($this->meta ?? []), ...$values];
    }

    /**
     * The text that has to be typed to confirm a destructive step.
     */
    public function confirmationPhrase(): ?string
    {
        if (! $this->type->isDestructive()) {
            return null;
        }

        return $this->type === StepType::RemoveOldSite ? $this->site?->domain : $this->targetServer?->name;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => StepType::class,
            'status' => StepStatus::class,
            'source_panel' => Panel::class,
            'target_panel' => Panel::class,
            'meta' => 'encrypted:array',
            'completed_at' => 'datetime',
        ];
    }
}
