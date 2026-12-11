<?php

namespace App\Http\Requests;

use App\Enums\Provider;
use App\Models\Connection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAccountRequest extends FormRequest
{
    protected $errorBag = 'account';

    public function provider(): Provider
    {
        $provider = Provider::tryFrom((string) $this->route('provider'));

        return $provider?->hasAccounts() ? $provider : abort(404);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $projects = collect(Connection::for($this->provider())->accounts());

        return [
            'name' => ['required', 'string', 'max:100', Rule::notIn($projects->pluck('name')->all())],
            'token' => ['required', 'string', 'max:10000', Rule::notIn($projects->pluck('token')->all())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.not_in' => 'This name is already in use.',
            'token.not_in' => 'This token is already saved.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('settings.edit').'?account='.$this->provider()->value.'#'.$this->provider()->value;
    }
}
