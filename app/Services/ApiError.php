<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Throwable;

class ApiError
{
    /**
     * A short, readable description of a failed API call.
     */
    public static function describe(Throwable $exception): string
    {
        if ($exception instanceof RequestException) {
            $response = $exception->response;
            $host = parse_url((string) $response->effectiveUri(), PHP_URL_HOST);

            $detail = $response->json('message')
                ?? $response->json('error.message')
                ?? $response->json('Message')
                ?? Str::limit(trim(strip_tags($response->body())), 200);

            $errors = collect($response->json('errors', []))->flatten()->implode(' ');

            return trim("{$host} answered {$response->status()}: {$detail} {$errors}");
        }

        if ($exception instanceof ConnectionException) {
            return 'Could not reach the API: '.$exception->getMessage();
        }

        return $exception->getMessage();
    }
}
