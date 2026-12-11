<?php

namespace App\Models;

use App\Enums\PlanStrategy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['strategy', 'vito_project_id', 'vito_project_name'])]
class MigrationPlan extends Model
{
    /**
     * @return HasMany<MigrationStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(MigrationStep::class)->orderBy('position');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'strategy' => PlanStrategy::class,
        ];
    }
}
