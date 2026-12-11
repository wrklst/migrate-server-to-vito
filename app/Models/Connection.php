<?php

namespace App\Models;

use App\Enums\Provider;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['provider', 'credentials', 'status', 'status_message', 'last_checked_at', 'last_synced_at'])]
class Connection extends Model
{
    public static function for(Provider $provider): self
    {
        return self::query()->firstOrNew(['provider' => $provider]);
    }

    public function value(string $key): ?string
    {
        $value = $this->credentials[$key] ?? $this->provider->defaults()[$key] ?? null;

        return filled($value) ? (string) $value : null;
    }

    public function isConfigured(): bool
    {
        if ($this->provider->hasAccounts()) {
            return $this->accounts() !== [];
        }

        return collect($this->provider->fields())
            ->filter(fn (array $field) => $field['required'] ?? false)
            ->every(fn (array $field) => filled($this->value($field['key'])));
    }

    /**
     * The accounts (or Hetzner projects) of the connection. Each one has its own API token.
     *
     * @return list<array{id: string, name: string, token: string}>
     */
    public function accounts(): array
    {
        return array_values($this->credentials['accounts'] ?? []);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => Provider::class,
            'credentials' => 'encrypted:array',
            'last_checked_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }
}
