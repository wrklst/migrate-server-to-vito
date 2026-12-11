<?php

namespace App\Models;

use App\Enums\SetupSupport;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['server_id', 'site_id', 'key', 'support', 'detail', 'data', 'acknowledged_at'])]
class SetupItem extends Model
{
    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Items the migration cannot carry over and nobody has taken responsibility for yet.
     *
     * @param  Builder<SetupItem>  $query
     */
    public function scopeBlocking(Builder $query): void
    {
        $query->where('support', SetupSupport::Unsupported)->whereNull('acknowledged_at');
    }

    public function isBlocking(): bool
    {
        return $this->support === SetupSupport::Unsupported && $this->acknowledged_at === null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'support' => SetupSupport::class,
            'data' => 'array',
            'acknowledged_at' => 'datetime',
        ];
    }
}
