<?php

namespace App\Services\Assistant;

use App\Models\AssistantConversation;
use InvalidArgumentException;

/**
 * The command line clients the assistant can drive, as registered in config/assistant.php, and starting a turn.
 */
class Clients
{
    /**
     * The client new conversations use.
     */
    public function default(): AssistantClient
    {
        return $this->get((string) config('assistant.client', 'claude'));
    }

    public function get(string $key): AssistantClient
    {
        $class = config("assistant.clients.{$key}.class");

        if (! is_string($class) || ! is_a($class, AssistantClient::class, true)) {
            throw new InvalidArgumentException("No assistant client \"{$key}\" in config/assistant.php.");
        }

        return app($class);
    }

    public function for(AssistantConversation $conversation): AssistantClient
    {
        return $this->get($conversation->client);
    }

    /**
     * Start a turn: the runner goes on in the background after the web request has been answered.
     */
    public function startTurn(AssistantConversation $conversation): void
    {
        $conversation->update(['status' => AssistantConversation::RUNNING, 'stop_requested' => false, 'heartbeat_at' => now(), 'pid' => null]);

        if (app()->runningUnitTests()) {
            return;
        }

        exec(sprintf(
            'cd %s && nohup %s artisan assistant:run %d >> %s 2>&1 &',
            escapeshellarg(base_path()), escapeshellarg($this->php()), $conversation->id, escapeshellarg(storage_path("logs/assistant-{$conversation->id}.log")),
        ));
    }

    private function php(): string
    {
        $configured = (string) config('assistant.php');

        if ($configured !== '') {
            return $configured;
        }

        // Herd answers web requests with php-fpm; the runner needs the command line PHP next to it.
        $herd = dirname(PHP_BINARY).'/php';

        return is_executable($herd) ? $herd : PHP_BINARY;
    }
}
