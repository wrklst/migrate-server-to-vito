<?php

namespace App\Http\Requests;

use App\Enums\Provider;
use App\Models\Connection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateConnectionRequest extends FormRequest
{
    public function provider(): Provider
    {
        return Provider::tryFrom((string) $this->route('provider')) ?? abort(404);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $saved = Connection::for($this->provider());
        $rules = [];

        foreach ($this->provider()->fields() as $field) {
            // A saved secret is never sent back to the browser, so leaving it empty keeps it.
            $keepsSaved = ($field['secret'] ?? false) && filled($saved->value($field['key']));

            $rules[$field['key']] = [
                ($field['required'] ?? false) && ! $keepsSaved ? 'required' : 'nullable',
                ...match ($field['type']) {
                    'url' => ['url:http,https', 'max:255'],
                    'number' => ['integer', 'min:1'],
                    'select' => [Rule::in(array_keys($field['options']))],
                    'textarea' => ['string', 'max:5000'],
                    default => ['string', 'max:10000'],
                },
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return collect($this->provider()->fields())
            ->mapWithKeys(fn (array $field) => [$field['key'] => strtolower($field['label'])])
            ->all();
    }
}
