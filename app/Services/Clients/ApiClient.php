<?php

namespace App\Services\Clients;

use App\Enums\Provider;
use App\Models\Connection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class ApiClient
{
    final public function __construct(protected Connection $connection) {}

    abstract public static function provider(): Provider;

    /**
     * Check the credentials and describe what they give access to.
     */
    abstract public function test(): string;

    /**
     * The client for the saved connection of the provider.
     */
    public static function make(): static
    {
        $connection = Connection::for(static::provider());

        if (! $connection->isConfigured()) {
            throw new RuntimeException(static::provider()->label().' is not connected yet. Add the credentials in the settings.');
        }

        return new static($connection);
    }

    protected function http(string $baseUrl): PendingRequest
    {
        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->timeout(30)
            ->throw();
    }
}
