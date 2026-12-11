<?php

use App\Enums\Provider;
use App\Models\Connection;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

test('saving a connection stores the key encrypted and tests it', function () {
    Http::fake(['api.spinupwp.app/*' => Http::response(['data' => [], 'pagination' => ['count' => 3]])]);

    $this->put(route('settings.update', 'spinupwp'), ['token' => 'secret-token-1234'])
        ->assertRedirect()
        ->assertSessionHas('success');

    $connection = Connection::for(Provider::SpinupWp);

    expect($connection->value('token'))->toBe('secret-token-1234')
        ->and($connection->status)->toBe('ok')
        ->and(DB::table('connections')->value('credentials'))->not->toContain('secret-token-1234');

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer secret-token-1234'));
});

test('several hetzner projects can be connected, each with its own token', function () {
    Http::fake(['api.hetzner.cloud/*' => Http::response(['servers' => [], 'meta' => ['pagination' => ['total_entries' => 2]]])]);

    $this->post(route('settings.accounts.store', 'hetzner'), ['name' => 'Clients', 'token' => 'token-aaaa'])->assertSessionHas('success');
    $this->post(route('settings.accounts.store', 'hetzner'), ['name' => 'Internal', 'token' => 'token-bbbb'])->assertSessionHas('success');

    $connection = Connection::for(Provider::Hetzner);

    expect($connection->accounts())->toHaveCount(2)
        ->and($connection->isConfigured())->toBeTrue()
        ->and($connection->status_message)->toContain('Clients: 2 servers')->toContain('Internal: 2 servers');

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer token-bbbb'));

    $this->get(route('settings.edit'))->assertSee('Clients')->assertSee('ends in bbbb')->assertDontSee('token-bbbb');
});

test('several cloudflare accounts can be connected and removed again', function () {
    Http::fake(['api.cloudflare.com/*' => Http::response(['result' => [], 'result_info' => ['total_count' => 4]])]);

    $this->post(route('settings.accounts.store', 'cloudflare'), ['name' => 'Agency', 'token' => 'cf-aaaa'])->assertSessionHas('success');
    $this->post(route('settings.accounts.store', 'cloudflare'), ['name' => 'Client', 'token' => 'cf-bbbb'])->assertSessionHas('success');

    $connection = Connection::for(Provider::Cloudflare);

    expect($connection->accounts())->toHaveCount(2)
        ->and($connection->status_message)->toContain('Agency: 4 zones')->toContain('Client: 4 zones');

    $this->delete(route('settings.accounts.destroy', ['cloudflare', $connection->accounts()[0]['id']]));

    expect(array_column(Connection::for(Provider::Cloudflare)->accounts(), 'name'))->toBe(['Client']);
});

test('an existing account can be renamed and keeps its token', function () {
    Connection::for(Provider::Hetzner)->fill(['credentials' => ['image' => 'ubuntu-24.04', 'accounts' => [
        ['id' => 'p1', 'name' => 'Default', 'token' => 'a'], ['id' => 'p2', 'name' => 'Internal', 'token' => 'b'],
    ]]])->save();

    $this->patch(route('settings.accounts.update', ['hetzner', 'p1']), ['name' => 'Internal'])->assertSessionHasErrorsIn('rename_p1', 'name');
    $this->patch(route('settings.accounts.update', ['hetzner', 'p1']), ['name' => 'Clients'])->assertSessionHas('success');

    expect(Connection::for(Provider::Hetzner))
        ->accounts()->toBe([['id' => 'p1', 'name' => 'Clients', 'token' => 'a'], ['id' => 'p2', 'name' => 'Internal', 'token' => 'b']])
        ->value('image')->toBe('ubuntu-24.04');
});

test('vito projects are read whether the list is wrapped or plain', function (array $body) {
    Http::fake(['vito.test/api/projects*' => Http::response($body)]);

    $this->put(route('settings.update', 'vito'), ['url' => 'https://vito.test', 'token' => 'v'])->assertSessionHas('success');

    expect(Connection::for(Provider::Vito)->status_message)->toBe('Connected. Projects: Clients, Internal.');
})->with([
    'plain list' => [[['id' => 1, 'name' => 'Clients'], ['id' => 2, 'name' => 'Internal']]],
    'paginated' => [['data' => [['id' => 1, 'name' => 'Clients'], ['id' => 2, 'name' => 'Internal']], 'links' => ['next' => null]]],
]);

test('a long forge token can be saved', function () {
    Http::fake(['forge.laravel.com/*' => Http::response(['data' => [], 'meta' => ['next_cursor' => null]])]);
    $token = str_repeat('a', 2500);

    $this->put(route('settings.update', 'forge'), ['token' => $token])->assertSessionHasNoErrors();

    expect(Connection::for(Provider::Forge)->value('token'))->toBe($token);
});

test('accounts cannot be added to a provider with a single token', function () {
    $this->post(route('settings.accounts.store', 'spinupwp'), ['name' => 'x', 'token' => 'y'])->assertNotFound();
});

test('a hetzner project needs a unique name and token', function () {
    Connection::for(Provider::Hetzner)->fill(['credentials' => ['accounts' => [['id' => 'p1', 'name' => 'Clients', 'token' => 'token-aaaa']]]])->save();

    $this->post(route('settings.accounts.store', 'hetzner'), ['name' => 'Clients', 'token' => 'token-aaaa'])
        ->assertSessionHasErrorsIn('account', ['name', 'token']);
});

test('removing a hetzner project forgets its token and unlinks its servers', function () {
    Connection::for(Provider::Hetzner)->fill(['credentials' => ['accounts' => [
        ['id' => 'p1', 'name' => 'Clients', 'token' => 'a'], ['id' => 'p2', 'name' => 'Internal', 'token' => 'b'],
    ]]])->save();
    $server = Server::factory()->create(['hetzner_project' => 'p1']);
    $other = Server::factory()->create(['hetzner_project' => 'p2']);

    $this->delete(route('settings.accounts.destroy', ['hetzner', 'p1']))->assertRedirect();

    expect(Connection::for(Provider::Hetzner)->accounts())->toHaveCount(1)
        ->and($server->refresh()->hetzner_id)->toBeNull()
        ->and($other->refresh()->hetzner_id)->not->toBeNull();
});

test('a rejected hetzner token is reported as a failed connection', function () {
    Http::fake(['api.hetzner.cloud/*' => Http::response(['error' => ['message' => 'the token is invalid']], 401)]);

    $this->post(route('settings.accounts.store', 'hetzner'), ['name' => 'Clients', 'token' => 'wrong'])->assertSessionHas('error');

    expect(Connection::for(Provider::Hetzner))
        ->status->toBe('failed')
        ->status_message->toContain('the token is invalid');
});

test('a saved key is never sent back to the browser and is kept when left empty', function () {
    Http::fake(['*' => Http::response(['data' => []])]);

    Connection::for(Provider::Vito)->fill(['credentials' => ['url' => 'https://vito.test', 'token' => 'vito-key-9876']])->save();

    $this->get(route('settings.edit'))->assertOk()->assertDontSee('vito-key-9876')->assertSee('ends in 9876');

    $this->put(route('settings.update', 'vito'), ['url' => 'https://vito.example.com', 'token' => '']);

    expect(Connection::for(Provider::Vito))
        ->value('token')->toBe('vito-key-9876')
        ->value('url')->toBe('https://vito.example.com');
});

test('a key is required for a new connection', function () {
    $this->put(route('settings.update', 'spinupwp'), ['token' => ''])->assertSessionHasErrors('token');
});
