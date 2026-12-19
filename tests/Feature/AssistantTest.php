<?php

use App\Enums\Mode;
use App\Enums\Provider;
use App\Models\AssistantConversation;
use App\Models\AssistantEvent;
use App\Models\Connection;
use App\Services\Assistant\AssistantClient;
use App\Services\Assistant\ClaudeCode;
use App\Services\Assistant\Clients;
use App\Services\Assistant\Risk;
use App\Services\Assistant\Runner;
use App\Services\Assistant\WorkingTree;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    chmod(base_path('tests/Fixtures/fake-claude.php'), 0755);
    config(['assistant.clients.claude.binary' => base_path('tests/Fixtures/fake-claude.php')]);
});

/**
 * A conversation with the user's message in it, as the page leaves it for the runner.
 */
function conversationAsking(string $message): AssistantConversation
{
    $conversation = AssistantConversation::start($message);
    AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => 'user', 'payload' => ['text' => $message]]);
    $conversation->update(['status' => AssistantConversation::RUNNING]);

    return $conversation;
}

test('a message starts a conversation and a turn in the background', function () {
    $this->postJson(route('assistant.store'), ['message' => "Check the backups\nof all sites"])
        ->assertOk()->assertJsonPath('url', route('assistant.show', 1));

    $conversation = AssistantConversation::query()->sole();

    expect($conversation)->title->toBe('Check the backups of all sites')->status->toBe(AssistantConversation::RUNNING)
        ->and($conversation->events()->sole())->kind->toBe('user')->payload->toBe(['text' => "Check the backups\nof all sites"]);

    // While Claude works on it, the next message waits.
    $this->postJson(route('assistant.store'), ['message' => 'And the certificates', 'conversation' => $conversation->id])
        ->assertStatus(409)->assertJsonPath('error', 'Claude is still working on the last message.');
});

test('a turn writes down the tool calls, their output and the answer, and continues the same session', function () {
    $conversation = conversationAsking('plain');

    app(Runner::class)->run($conversation);
    $conversation->refresh();

    expect($conversation)->status->toBe(AssistantConversation::IDLE)->session_started->toBeTrue()->cost_usd->toBe(0.25)
        ->and($conversation->events()->pluck('kind')->all())->toBe(['user', 'tool_use', 'tool_result', 'text', 'result'])
        ->and($conversation->events()->where('kind', 'tool_result')->sole()->payload['content'])->toContain('"mode": "admin"')
        ->and($conversation->events()->where('kind', 'text')->sole()->payload['text'])->toBe("Session {$conversation->session_id}. **Nothing** needs attention.");

    // The next turn resumes the session instead of starting a new one.
    expect(app(ClaudeCode::class)->command($conversation))->toContain('--resume')->not->toContain('--session-id')->toContain('--permission-prompt-tool');

    $html = $this->getJson(route('assistant.events', $conversation).'?after=0')->assertOk()
        ->assertJsonPath('status', 'idle')->assertJsonCount(5, 'events')->collect('events')->pluck('html')->implode('');

    expect($html)->toContain('<strong>Nothing</strong>')->toContain('php artisan admin:status');
});

test('an answer given in the browser is handed to claude code, for this conversation only', function () {
    $conversation = conversationAsking('ask');

    // The answer the user gives to the prompt "pre-1" while the turn runs.
    AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => 'permission', 'status' => AssistantEvent::ALLOWED_SESSION, 'payload' => [
        'request_id' => 'pre-1', 'tool' => 'Bash', 'input' => ['command' => 'php artisan admin:status'],
        'suggestions' => [['type' => 'addRules', 'rules' => [['toolName' => 'Bash', 'ruleContent' => 'php artisan admin:status']], 'behavior' => 'allow', 'destination' => 'localSettings'], ['type' => 'setMode', 'mode' => 'acceptEdits', 'destination' => 'session']],
    ]]);

    app(Runner::class)->run($conversation);

    $output = $conversation->events()->where('kind', 'tool_result')->sole()->payload['content'];

    // Allowed with the suggested rule, kept for the session and not written into the project's settings; a change of
    // the permission mode is not taken over.
    expect($output)->toContain('"behavior":"allow"')->toContain('"destination":"session"')->toContain('"ruleContent":"php artisan admin:status"')
        ->not->toContain('localSettings')->not->toContain('acceptEdits');
});

test('a prompt claude code withdraws is no longer offered, and nothing pending outlives the turn', function () {
    $conversation = conversationAsking('cancel');

    app(Runner::class)->run($conversation);

    expect($conversation->events()->where('kind', 'permission')->sole())->status->toBe(AssistantEvent::CANCELLED)
        ->payload->toMatchArray(['tool' => 'Bash', 'description' => 'Show the status', 'tool_use_id' => 'tool-1']);
});

test('stop interrupts the turn and denies what is still asked', function () {
    $conversation = conversationAsking('wait');
    $conversation->update(['stop_requested' => true]);

    app(Runner::class)->run($conversation);

    expect($conversation->events()->where('kind', 'result')->sole()->payload)->toMatchArray(['interrupted' => true, 'is_error' => false])
        ->and($conversation->refresh())->status->toBe(AssistantConversation::IDLE)->stop_requested->toBeFalse();
});

test('the user answers a prompt in the browser, once', function () {
    $conversation = AssistantConversation::start('x');
    $prompt = AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => 'permission', 'status' => AssistantEvent::PENDING, 'payload' => [
        'request_id' => 'r-1', 'tool' => 'Bash', 'input' => ['command' => 'rm -rf /home/old'], 'description' => 'Remove the old site', 'blocked_path' => null, 'suggestions' => [],
    ]]);

    $this->get(route('assistant.show', $conversation))->assertOk()
        ->assertSee('Claude Code')->assertSee('wants to use')->assertSee('rm -rf /home/old')->assertSee('Allow')->assertSee('Decline')
        // Without a rule to keep, there is nothing to allow for the whole conversation.
        ->assertDontSee('Allow for this conversation');

    $this->postJson(route('assistant.answer', $prompt), ['answer' => 'denied'])->assertOk()->assertSee('Declined: Bash');
    $this->postJson(route('assistant.answer', $prompt), ['answer' => 'allowed'])->assertStatus(409);

    expect(app(ClaudeCode::class)->answer($prompt->refresh())['response']['response'])->toMatchArray(['behavior' => 'deny']);
});

test('a runner that died leaves the conversation free again', function () {
    $conversation = conversationAsking('plain');
    $conversation->update(['pid' => 999999, 'heartbeat_at' => now()->subMinutes(5)]);

    $this->getJson(route('assistant.events', $conversation))->assertOk()->assertJsonPath('status', 'idle');

    expect($conversation->events()->where('kind', 'error')->sole()->payload['message'])->toContain('stopped without finishing');
});

test('the dashboard hands a task to the assistant, and the assistant page opens the recent conversation', function () {
    $this->get(route('assistant.index', ['prompt' => 'Deploy support.example.com']))->assertOk()
        ->assertSee('Deploy support.example.com</textarea>', false);

    $conversation = AssistantConversation::start('Earlier');

    $this->get(route('assistant.index'))->assertRedirect(route('assistant.show', $conversation));
    $this->get(route('assistant.index', ['new' => 1]))->assertOk()->assertSee('What should Claude do');
});

test('without claude code on the machine the page says so', function () {
    $this->app->instance(ClaudeCode::class, new class extends ClaudeCode
    {
        public function binary(): string
        {
            throw new RuntimeException('not found');
        }
    });

    $this->get(route('assistant.index', ['new' => 1]))->assertOk()->assertSee('Claude Code was not found on this machine');
});

test('the page says which client, version and model answer, and a new conversation can choose its model', function () {
    $this->get(route('assistant.index', ['new' => 1]))->assertOk()
        ->assertSee('Claude Code')->assertSee('model chosen by Claude Code')
        ->assertSee('<option value="sonnet">Sonnet</option>', false);

    $this->postJson(route('assistant.store'), ['message' => 'plain', 'model' => 'sonnet'])->assertOk();
    $this->postJson(route('assistant.store'), ['message' => 'plain', 'model' => 'gpt-9'])->assertUnprocessable();

    $conversation = AssistantConversation::query()->sole();

    expect($conversation)->client->toBe('claude')->requested_model->toBe('sonnet')
        ->and(app(ClaudeCode::class)->command($conversation))->toContain('--model')->toContain('sonnet');

    app(Runner::class)->run($conversation);

    // The model the program says it uses is what the page shows from then on.
    expect($conversation->refresh()->model)->toBe('claude-sonnet-test');
    $this->get(route('assistant.show', $conversation))->assertSee('claude-sonnet-test');
    $this->getJson(route('assistant.events', $conversation))->assertJsonPath('model', 'claude-sonnet-test');
});

test('another command line client runs through the same interface', function () {
    config(['assistant.clients.echo' => ['class' => EchoClient::class], 'assistant.client' => 'echo']);

    $this->postJson(route('assistant.store'), ['message' => 'hello'])->assertOk();
    $conversation = AssistantConversation::query()->sole();

    expect($conversation->client)->toBe('echo');

    app(Runner::class)->run($conversation);

    expect($conversation->events()->pluck('kind')->all())->toBe(['user', 'text', 'result'])
        ->and($conversation->events()->where('kind', 'text')->sole()->payload['text'])->toBe('echo: hello')
        ->and($conversation->refresh()->model)->toBe('echo-1');

    $this->get(route('assistant.show', $conversation))->assertSee('Echo 1.0')->assertSee('echo-1');
    expect(fn () => app(Clients::class)->get('nope'))->toThrow(InvalidArgumentException::class, 'No assistant client "nope"');
});

/**
 * The smallest client: a program that answers every line with the line itself. It shows what another client, like
 * Codex, has to provide.
 */
class EchoClient implements AssistantClient
{
    public function key(): string
    {
        return 'echo';
    }

    public function name(): string
    {
        return 'Echo';
    }

    public function available(): bool
    {
        return true;
    }

    public function version(): ?string
    {
        return '1.0';
    }

    public function models(): array
    {
        return ['' => 'Default'];
    }

    public function command(AssistantConversation $conversation): array
    {
        return [PHP_BINARY, '-r', '$l = json_decode(fgets(STDIN), true); echo json_encode(["model" => "echo-1"]), "\n", json_encode(["say" => "echo: ".$l["text"]]), "\n", json_encode(["done" => true]), "\n";'];
    }

    public function environment(): array
    {
        return [];
    }

    public function lines(AssistantConversation $conversation, string $message): array
    {
        return [['text' => $message]];
    }

    public function read(array $line): array
    {
        return match (true) {
            isset($line['model']) => [['model' => $line['model']]],
            isset($line['say']) => [['text' => $line['say']]],
            isset($line['done']) => [['result' => ['subtype' => 'success', 'is_error' => false, 'duration_ms' => 1, 'cost_usd' => 0]]],
            default => [],
        };
    }

    public function answer(AssistantEvent $prompt): array
    {
        return [];
    }

    public function interrupt(): array
    {
        return [];
    }
}

test('a change to a file is shown as a diff, in the prompt and in the tool call', function () {
    $conversation = AssistantConversation::start('x');
    $input = ['file_path' => base_path('app/Example.php'), 'old_string' => "return 1;\n", 'new_string' => "return 2;\n<script>alert(1)</script>"];
    AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => 'permission', 'status' => AssistantEvent::PENDING, 'payload' => [
        'request_id' => 'r-1', 'tool' => 'Edit', 'input' => $input, 'description' => null, 'blocked_path' => null, 'suggestions' => [],
    ]]);
    AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => 'tool_use', 'payload' => ['id' => 't-1', 'name' => 'Write', 'input' => ['file_path' => base_path('new.txt'), 'content' => "hello\nworld"]]]);

    $this->get(route('assistant.show', $conversation))->assertOk()
        ->assertSee('app/Example.php')->assertSeeInOrder(['-', 'return 1;', '+', 'return 2;'])
        // Code in a change is shown, never run.
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('new.txt')->assertSee('whole file')->assertSee('world');
});

test('the uncommitted changes of the repository are listed with their diffs', function () {
    $repository = sys_get_temp_dir().'/assistant-tree-'.uniqid();
    mkdir($repository);
    $git = fn (string ...$arguments) => Process::path($repository)->run(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', ...$arguments])->throw();
    $git('init', '-q', '-b', 'main');
    file_put_contents("{$repository}/a.txt", "one\n");
    $git('add', '.');
    $git('commit', '-q', '-m', 'first');
    file_put_contents("{$repository}/a.txt", "two\n");
    file_put_contents("{$repository}/b.txt", "new\n");

    $changes = (new WorkingTree($repository))->changes();

    expect($changes['branch'])->toBe('main')
        ->and(array_column($changes['files'], 'status', 'path'))->toBe(['a.txt' => 'modified', 'b.txt' => 'added'])
        ->and($changes['files'][0]['diff'])->toContain('-one')->toContain('+two')
        ->and($changes['files'][1]['diff'])->toContain('+new');

    expect((new WorkingTree(sys_get_temp_dir()))->changes())->toBeNull();

    File::deleteDirectory($repository);
});

test('in admin mode the assistant is about vito, and may read its state without asking', function () {
    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.example', 'token' => 't']])->save();
    Mode::Admin->activate();

    $command = app(ClaudeCode::class)->command(AssistantConversation::start('gibt es was zu tun?'));
    $prompt = $command[array_search('--append-system-prompt', $command) + 1];

    expect($prompt)->toContain('VitoDeploy (https://vito.example)')->toContain('"Is there anything to do?" means: what')
        ->toContain('php artisan admin:status')->toContain('unless they clearly ask about the code of this tool')
        ->and($command)->toContain('Bash(php artisan admin:status:*)')->toContain('Bash(php artisan admin:sites:*)')
        // Nothing that changes anything runs without a prompt.
        ->not->toContain('Bash(php artisan admin:cron:*)')->not->toContain('Bash(php artisan admin:deploy:*)');

    Mode::Migration->activate();

    expect(implode(' ', app(ClaudeCode::class)->command(AssistantConversation::start('x'))))
        ->toContain('migrating servers from SpinupWP and Laravel Forge')->toContain('Bash(php artisan migrator:status:*)')
        ->not->toContain('admin:status');
});

test('risky actions are told apart from the rest', function (string $tool, array $input, ?string $reason) {
    // Paths of the project are given relative to it: the list is read before the application starts.
    if (isset($input['file_path']) && ! str_starts_with($input['file_path'], '/')) {
        $input['file_path'] = base_path($input['file_path']);
    }

    expect(Risk::reason($tool, $input))->toBe($reason);
})->with([
    'a status' => ['Bash', ['command' => 'php artisan admin:status --fresh'], null],
    'reading on a server' => ['Bash', ['command' => "ssh vito@203.0.113.1 'wp plugin list --path=/home/a/a.example'"], null],
    'tests' => ['Bash', ['command' => 'php artisan test --compact'], null],
    'deleting on a server' => ['Bash', ['command' => "ssh vito@203.0.113.1 'sudo rm -rf /home/old'"], 'It deletes files.'],
    'pushing' => ['Bash', ['command' => 'git add -A && git commit -m x && git push'], 'It changes the repository beyond this machine, or throws work away.'],
    'deploying' => ['Bash', ['command' => 'php artisan admin:deploy shop.example'], 'It deploys a live site or switches the mode.'],
    'a step of the migration' => ['Bash', ['command' => 'php artisan migrator:step 12 --run --confirm=web-1'], 'It forces or confirms a destructive step.'],
    'DNS' => ['Bash', ['command' => 'curl -s https://api.bunny.net/dnszone'], 'It may change DNS.'],
    'rewriting a database' => ['Bash', ['command' => 'wp search-replace old.example new.example'], 'It rewrites a database.'],
    'trying a rewrite' => ['Bash', ['command' => 'wp search-replace old.example new.example --dry-run'], null],
    'a service' => ['Bash', ['command' => 'sudo systemctl restart nginx'], 'It stops or restarts a service.'],
    'editing the project' => ['Edit', ['file_path' => 'app/Models/Site.php'], null],
    'editing the settings' => ['Edit', ['file_path' => '.env'], 'It changes the settings, the rules or the git data of this project.'],
    'writing elsewhere' => ['Write', ['file_path' => '/etc/hosts'], 'It changes a file outside this project.'],
]);

test('in auto mode what is not risky is allowed by itself', function () {
    $conversation = conversationAsking('ask');
    $conversation->update(['permission_mode' => AssistantConversation::AUTO]);

    app(Runner::class)->run($conversation);

    expect($conversation->events()->where('kind', 'permission')->sole())->status->toBe(AssistantEvent::ALLOWED)->payload->toHaveKey('automatic', true)
        ->and($conversation->events()->where('kind', 'tool_result')->sole()->payload['content'])->toContain('"behavior":"allow"');

    $this->get(route('assistant.show', $conversation))->assertSee('Allowed automatically: Bash')
        ->assertSee('<option value="auto" selected>', false);
});

test('in auto mode a risky action still waits for the user, with the reason', function () {
    $conversation = conversationAsking('risky');
    $conversation->update(['permission_mode' => AssistantConversation::AUTO]);

    app(Runner::class)->run($conversation);

    // It was not allowed; it waited until it was withdrawn, and said why it was asked.
    expect($conversation->events()->where('kind', 'permission')->sole())->status->toBe(AssistantEvent::CANCELLED)
        ->payload->toHaveKey('risk', 'It deletes files.');
});

test('the mode is switched from the page, and what is allowed for a conversation holds for its next turns', function () {
    $conversation = AssistantConversation::start('x');
    $this->patchJson(route('assistant.permissions', $conversation), ['permission_mode' => 'auto'])->assertOk();
    $this->patchJson(route('assistant.permissions', $conversation), ['permission_mode' => 'everything'])->assertUnprocessable();
    expect($conversation->refresh()->permission_mode)->toBe('auto');

    $prompt = AssistantEvent::query()->create(['conversation_id' => $conversation->id, 'kind' => 'permission', 'status' => AssistantEvent::PENDING, 'payload' => [
        'request_id' => 'r-1', 'tool' => 'Bash', 'input' => ['command' => 'git status'],
        'suggestions' => [['type' => 'addRules', 'rules' => [['toolName' => 'Bash', 'ruleContent' => 'git status:*']], 'behavior' => 'allow', 'destination' => 'localSettings'], ['type' => 'addDirectories', 'directories' => ['/tmp/x'], 'destination' => 'session'], ['type' => 'setMode', 'mode' => 'acceptEdits', 'destination' => 'session']],
    ]]);

    $this->postJson(route('assistant.answer', $prompt), ['answer' => 'allowed_session'])->assertOk();

    expect(app(ClaudeCode::class)->command($conversation->refresh()))->toContain('Bash(git status:*)')->toContain('--add-dir')->toContain('/tmp/x')
        ->not->toContain('acceptEdits');

    // A new conversation starts in the mode chosen for it.
    $this->postJson(route('assistant.store'), ['message' => 'y', 'permission_mode' => 'auto'])->assertOk();
    expect(AssistantConversation::query()->latest('id')->first()->permission_mode)->toBe('auto');
});
