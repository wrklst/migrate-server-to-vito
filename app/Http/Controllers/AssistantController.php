<?php

namespace App\Http\Controllers;

use App\Models\AssistantConversation;
use App\Models\AssistantEvent;
use App\Services\Assistant\Clients;
use App\Services\Assistant\WorkingTree;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The local Claude Code in the browser: conversations, their live transcript, and the answers to its permission
 * prompts.
 */
class AssistantController extends Controller
{
    public function index(Request $request, Clients $clients): View|RedirectResponse
    {
        // Straight into the conversation of the last hour, unless a new one is asked for.
        $recent = AssistantConversation::query()->where('updated_at', '>', now()->subHour())->latest('updated_at')->first();

        if ($recent && ! $request->has('new') && ! $request->filled('prompt')) {
            return to_route('assistant.show', $recent);
        }

        return view('assistant', $this->page(null, $clients, (string) $request->query('prompt', '')));
    }

    public function show(AssistantConversation $conversation, Clients $clients): View
    {
        return view('assistant', $this->page($conversation, $clients));
    }

    public function store(Request $request, Clients $clients): RedirectResponse|JsonResponse
    {
        $client = $clients->default();
        $data = $request->validate(['message' => 'required|string|max:20000', 'model' => ['nullable', 'string', 'in:'.implode(',', array_keys($client->models()))], 'permission_mode' => 'nullable|in:ask,auto']);
        $text = trim((string) $data['message']);
        $conversation = $request->filled('conversation')
            ? AssistantConversation::query()->findOrFail($request->integer('conversation'))
            : AssistantConversation::start($text, $client->key(), $data['model'] ?? null, $data['permission_mode'] ?? AssistantConversation::ASK);

        $this->releaseIfStale($conversation);

        if ($conversation->isRunning()) {
            return $this->answer($request, $conversation, 'Claude is still working on the last message.', 409);
        }

        AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => 'user', 'payload' => ['text' => $text]]);
        $conversation->touch();
        $clients->startTurn($conversation);

        return $this->answer($request, $conversation);
    }

    /**
     * What happened since the page last asked, and the permission prompts, whose state changes.
     */
    public function events(Request $request, AssistantConversation $conversation, Clients $clients): JsonResponse
    {
        $this->releaseIfStale($conversation);
        $name = $clients->for($conversation)->name();

        $after = $request->integer('after');
        $events = $conversation->events()->where(fn ($query) => $query->where('id', '>', $after)->orWhere('kind', 'permission'))->orderBy('id')->get();

        return response()->json([
            'status' => $conversation->status,
            'cost' => $conversation->cost_usd,
            'model' => $conversation->model,
            'events' => $events->map(fn (AssistantEvent $event): array => [
                'id' => $event->id,
                'kind' => $event->kind,
                'status' => $event->status,
                'tool_use_id' => $event->payload['tool_use_id'] ?? null,
                'html' => view('assistant.event', ['event' => $event, 'clientName' => $name])->render(),
            ])->values(),
        ]);
    }

    public function decide(Request $request, AssistantEvent $event, Clients $clients): JsonResponse
    {
        abort_unless($event->isPendingPermission(), 409, 'This prompt was answered already or is no longer waiting.');

        $event->update(['status' => $request->validate(['answer' => 'required|in:allowed,allowed_session,denied'])['answer']]);

        // "For this conversation" holds for its next turns too, which start the program anew.
        if ($event->status === AssistantEvent::ALLOWED_SESSION) {
            $event->conversation->allowForConversation(array_values(array_filter(
                $event->payload['suggestions'] ?? [],
                fn (mixed $s): bool => is_array($s) && in_array($s['type'] ?? '', ['addRules', 'addDirectories'], true),
            )));
        }

        return response()->json(['html' => view('assistant.event', ['event' => $event, 'clientName' => $clients->for($event->conversation)->name()])->render()]);
    }

    /**
     * The changes in the project's repository that are not committed yet.
     */
    public function changes(WorkingTree $tree): JsonResponse
    {
        return response()->json(['html' => view('assistant.changes', ['changes' => $tree->changes()])->render()]);
    }

    /**
     * Ask every time, or by itself for all but risky actions. Takes effect at once, also for a prompt that waits.
     */
    public function permissions(Request $request, AssistantConversation $conversation): JsonResponse
    {
        $conversation->update(['permission_mode' => $request->validate(['permission_mode' => 'required|in:ask,auto'])['permission_mode']]);

        return response()->json(['permission_mode' => $conversation->permission_mode]);
    }

    public function stop(AssistantConversation $conversation): JsonResponse
    {
        if ($conversation->isRunning()) {
            $conversation->update(['stop_requested' => true]);
        }

        return response()->json(['status' => $conversation->status]);
    }

    public function destroy(AssistantConversation $conversation): RedirectResponse
    {
        abort_if($conversation->isRunning() && ! $conversation->isStale(), 409, 'Stop the conversation first.');

        $conversation->delete();

        return to_route('assistant.index', ['new' => 1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function page(?AssistantConversation $conversation, Clients $clients, string $prompt = ''): array
    {
        if ($conversation) {
            $this->releaseIfStale($conversation);
        }

        $client = $conversation ? $clients->for($conversation) : $clients->default();

        return [
            'conversation' => $conversation,
            'conversations' => AssistantConversation::query()->latest('updated_at')->limit(40)->get(),
            'events' => $conversation?->events()->orderBy('id')->get() ?? collect(),
            'client' => $client,
            'available' => $client->available(),
            'prompt' => $prompt,
        ];
    }

    private function answer(Request $request, AssistantConversation $conversation, ?string $error = null, int $status = 200): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['conversation' => $conversation->id, 'url' => route('assistant.show', $conversation), 'error' => $error], $status);
        }

        return to_route('assistant.show', $conversation)->with($error ? 'error' : 'status', $error);
    }

    /**
     * A runner that died leaves its conversation free again, with a word about it.
     */
    private function releaseIfStale(AssistantConversation $conversation): void
    {
        if ($conversation->isStale()) {
            AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => 'error', 'payload' => ['message' => 'Claude Code stopped without finishing this turn. See storage/logs/assistant-'.$conversation->id.'.log.']]);
            $conversation->events()->where('kind', 'permission')->where('status', AssistantEvent::PENDING)->update(['status' => AssistantEvent::CANCELLED]);
            $conversation->update(['status' => AssistantConversation::IDLE, 'pid' => null]);
        }
    }
}
