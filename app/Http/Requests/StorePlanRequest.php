<?php

namespace App\Http\Requests;

use App\Enums\Panel;
use App\Enums\PlanStrategy;
use App\Models\Server;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePlanRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'strategy' => ['required', Rule::enum(PlanStrategy::class)],
            'vito_project' => [Server::query()->where('is_demo', true)->exists() ? 'nullable' : 'required', 'integer'],
            'parking' => ['nullable', 'integer', Rule::exists('servers', 'id')->where('panel', Panel::Vito->value)],
            'order' => ['required', 'array'],
            'order.*' => ['required', 'integer', 'min:1', 'max:999'],
            'servers' => ['required', 'array', $this->filled('parking') || in_array($this->input('strategy'), [PlanStrategy::Offline->value, PlanStrategy::OfflineVolume->value], true) ? 'min:1' : 'min:2'],
            'servers.*' => ['integer', Rule::exists('servers', 'id')->whereIn('panel', array_column(Panel::sources(), 'value'))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'vito_project.required' => 'Pick the Vito project the rebuilt servers are added to.',
            'servers.required' => 'Select the servers to migrate.',
            'servers.min' => 'Select at least two servers, so one can be emptied onto the other, or pick a Vito server to park sites on.',
        ];
    }
}
