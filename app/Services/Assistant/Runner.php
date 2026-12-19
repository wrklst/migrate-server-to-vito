<?php

namespace App\Services\Assistant;

use App\Models\AssistantConversation;
use App\Models\AssistantEvent;
use DateTimeInterface;
use Illuminate\Support\Str;
use Throwable;

/**
 * One turn of a conversation: start the client's program, hand it the user's message, write down what it does, pass
 * the user's answers to its permission prompts back to it, and end when it is through. What the program's lines mean
 * is the client's business (AssistantClient::read); this only knows the neutral events.
 */
class Runner
{
    /** Tool output kept in the database; the rest is cut, as a terminal would scroll it away. */
    private const int MAX_OUTPUT = 20000;

    /** @var resource|null */
    private $stdin = null;

    private bool $interrupted = false;

    private AssistantClient $client;

    public function __construct(private Clients $clients) {}

    public function run(AssistantConversation $conversation): void
    {
        $this->client = $this->clients->for($conversation);
        $this->interrupted = false;
        $message = $conversation->events()->where('kind', 'user')->latest('id')->first();

        if ($message === null) {
            $conversation->update(['status' => AssistantConversation::IDLE]);

            return;
        }

        try {
            $process = proc_open($this->client->command($conversation), [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(), $this->client->environment());
        } catch (Throwable $exception) {
            $process = false;
            $failure = $exception->getMessage();
        }

        if (! is_resource($process)) {
            $this->event($conversation, 'error', ['message' => $failure ?? "{$this->client->name()} could not be started."]);
            $conversation->update(['status' => AssistantConversation::IDLE]);

            return;
        }

        [$this->stdin, $stdout, $stderr] = $pipes;
        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);
        // The runner is what has to stay alive; the program is its child.
        $conversation->update(['pid' => getmypid(), 'heartbeat_at' => now(), 'client_version' => $this->client->version()]);
        $this->log($conversation, 'started '.$this->client->name().' (pid '.proc_get_status($process)['pid'].')');

        foreach ($this->client->lines($conversation, (string) $message->payload['text']) as $line) {
            $this->send($line);
        }

        $buffer = '';
        $errors = '';
        $finished = false;
        $deadline = now()->addMinutes(config('assistant.turn_timeout_minutes', 60));
        $lastBeat = microtime(true);

        try {
            while (! $finished) {
                $read = [$stdout, $stderr];
                $write = $except = null;

                if (@stream_select($read, $write, $except, 0, 250000) === false) {
                    break;
                }

                foreach ($read as $stream) {
                    $chunk = (string) fread($stream, 65536);

                    if ($stream === $stderr) {
                        $errors = substr($errors.$chunk, -4000);

                        continue;
                    }

                    $buffer .= $chunk;

                    while (($newline = strpos($buffer, "\n")) !== false) {
                        $line = json_decode(trim(substr($buffer, 0, $newline)), true);
                        $buffer = substr($buffer, $newline + 1);

                        if (is_array($line)) {
                            $finished = $this->record($conversation, $this->client->read($line)) || $finished;
                        }
                    }
                }

                $this->passAnswers($conversation);
                $this->interruptIfAsked($conversation, $deadline);

                if (microtime(true) - $lastBeat > 2) {
                    $conversation->update(['heartbeat_at' => now()]);
                    $lastBeat = microtime(true);
                }

                if (! proc_get_status($process)['running'] && feof($stdout)) {
                    break;
                }
            }

            if (! $finished) {
                $this->event($conversation, 'error', ['message' => trim("{$this->client->name()} stopped before the turn was through.\n".trim($errors))]);
            }

            $this->log($conversation, $finished ? 'turn finished' : 'turn ended without a result: '.trim($errors));
        } catch (Throwable $exception) {
            $this->event($conversation, 'error', ['message' => 'The runner failed: '.$exception->getMessage()]);
        } finally {
            if (is_resource($this->stdin)) {
                fclose($this->stdin);
            }

            // What still waits for an answer will not get one any more.
            $conversation->events()->where('kind', 'permission')->where('status', AssistantEvent::PENDING)->update(['status' => AssistantEvent::CANCELLED]);
            $this->stop($process, $pipes);
            $conversation->update(['status' => AssistantConversation::IDLE, 'pid' => null, 'stop_requested' => false, 'heartbeat_at' => now()]);
        }
    }

    /**
     * Write down what the client says happened. True once the turn is through.
     *
     * @param  list<array<string, mixed>>  $events
     */
    private function record(AssistantConversation $conversation, array $events): bool
    {
        $finished = false;

        foreach ($events as $event) {
            match (array_key_first($event)) {
                'session' => $conversation->session_started ? null : $conversation->update(['session_started' => true]),
                'model' => $conversation->update(['model' => $event['model']]),
                'text' => $this->event($conversation, 'text', ['text' => $event['text']]),
                'tool_use' => $this->event($conversation, 'tool_use', $event['tool_use']),
                'tool_result' => $this->event($conversation, 'tool_result', [...$event['tool_result'], 'content' => Str::limit((string) $event['tool_result']['content'], self::MAX_OUTPUT, "\n…")]),
                'permission' => AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => 'permission', 'status' => AssistantEvent::PENDING, 'payload' => $event['permission']]),
                'cancel' => $conversation->events()->where('kind', 'permission')->where('status', AssistantEvent::PENDING)->get()
                    ->filter(fn (AssistantEvent $prompt): bool => $prompt->payload['request_id'] === $event['cancel'])
                    ->each(fn (AssistantEvent $prompt) => $prompt->update(['status' => AssistantEvent::CANCELLED])),
                'reply' => $this->send($event['reply']),
                'result' => $finished = $this->finish($conversation, $event['result']),
                default => null,
            };
        }

        return $finished;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function finish(AssistantConversation $conversation, array $result): bool
    {
        $this->event($conversation, 'result', [...$result, 'is_error' => $result['is_error'] && ! $this->interrupted, 'interrupted' => $this->interrupted]);
        $conversation->update(['cost_usd' => $conversation->cost_usd + (float) ($result['cost_usd'] ?? 0)]);

        return true;
    }

    /**
     * Hand the program the answers the user gave in the browser since the last look.
     */
    private function passAnswers(AssistantConversation $conversation): void
    {
        $this->answerByItself($conversation);

        $answered = $conversation->events()->where('kind', 'permission')->where('answer_sent', false)
            ->whereIn('status', [AssistantEvent::ALLOWED, AssistantEvent::ALLOWED_SESSION, AssistantEvent::DENIED])->get();

        foreach ($answered as $prompt) {
            $this->send($this->client->answer($prompt));
            $prompt->update(['answer_sent' => true]);
        }
    }

    /**
     * In auto mode what is not risky is allowed without the user; what is risky waits for them, with the reason. The
     * mode is read every time, so switching it on lets a waiting prompt through at once.
     */
    private function answerByItself(AssistantConversation $conversation): void
    {
        $mode = AssistantConversation::query()->whereKey($conversation->id)->value('permission_mode');
        $waiting = $conversation->events()->where('kind', 'permission')->where('status', AssistantEvent::PENDING)->get();

        foreach ($waiting as $prompt) {
            $reason = Risk::reason((string) $prompt->payload['tool'], (array) ($prompt->payload['input'] ?? []));

            if ($mode === AssistantConversation::AUTO && $reason === null) {
                $prompt->update(['status' => AssistantEvent::ALLOWED, 'payload' => [...$prompt->payload, 'automatic' => true]]);
            } elseif ($reason !== null && ! isset($prompt->payload['risk'])) {
                $prompt->update(['payload' => [...$prompt->payload, 'risk' => $reason]]);
            }
        }
    }

    private function interruptIfAsked(AssistantConversation $conversation, DateTimeInterface $deadline): void
    {
        if ($this->interrupted) {
            return;
        }

        $asked = (bool) AssistantConversation::query()->whereKey($conversation->id)->value('stop_requested');

        if ($asked || now()->greaterThan($deadline)) {
            $this->interrupted = true;
            $this->send($this->client->interrupt());
            // Prompts nobody will answer any more are declined, so the program is not left waiting.
            $conversation->events()->where('kind', 'permission')->where('status', AssistantEvent::PENDING)->update(['status' => AssistantEvent::DENIED]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function event(AssistantConversation $conversation, string $kind, array $payload): void
    {
        AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => $kind, 'payload' => $payload]);
    }

    private function log(AssistantConversation $conversation, string $line): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        @file_put_contents(storage_path("logs/assistant-{$conversation->id}.log"), '['.now()->toDateTimeString()."] {$line}\n", FILE_APPEND);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function send(array $message): void
    {
        if (is_resource($this->stdin)) {
            @fwrite($this->stdin, json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            @fflush($this->stdin);
        }
    }

    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     */
    private function stop($process, array $pipes): void
    {
        foreach ([1, 2] as $index) {
            if (is_resource($pipes[$index] ?? null)) {
                fclose($pipes[$index]);
            }
        }

        // The program ends by itself when its input closes; one that does not is ended.
        for ($i = 0; $i < 50 && proc_get_status($process)['running']; $i++) {
            usleep(100000);
        }

        if (proc_get_status($process)['running']) {
            proc_terminate($process);
        }

        proc_close($process);
    }
}
