<?php

namespace App\Http\Controllers;

use App\Enums\Provider;
use App\Http\Requests\StoreAccountRequest;
use App\Http\Requests\UpdateConnectionRequest;
use App\Models\Connection;
use App\Models\DnsRecord;
use App\Models\Server;
use App\Services\ApiError;
use App\Services\Clients\ApiClient;
use App\Services\Clients\BunnyClient;
use App\Services\Clients\CloudflareClient;
use App\Services\Clients\ForgeClient;
use App\Services\Clients\HetznerClient;
use App\Services\Clients\SpinupWpClient;
use App\Services\Clients\VitoClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class SettingsController extends Controller
{
    public function edit(): View
    {
        return view('settings', [
            'connections' => collect(Provider::cases())->map(fn (Provider $provider) => Connection::for($provider)),
        ]);
    }

    public function update(UpdateConnectionRequest $request): RedirectResponse
    {
        $provider = $request->provider();
        $connection = Connection::for($provider);
        $credentials = $connection->credentials ?? [];

        foreach ($provider->fields() as $field) {
            $value = $request->validated($field['key']);

            if (blank($value) && ($field['secret'] ?? false)) {
                continue;
            }

            $credentials[$field['key']] = is_string($value) ? trim($value) : $value;
        }

        $connection->fill(['credentials' => $credentials])->save();

        return $this->check($connection);
    }

    public function storeAccount(StoreAccountRequest $request): RedirectResponse
    {
        $connection = Connection::for($request->provider());
        $credentials = $connection->credentials ?? [];

        $credentials['accounts'][] = [
            'id' => Str::lower(Str::random(8)),
            'name' => trim($request->validated('name')),
            'token' => trim($request->validated('token')),
        ];

        $connection->fill(['credentials' => $credentials])->save();

        return $this->check($connection);
    }

    public function renameAccount(Request $request, Provider $provider, string $account): RedirectResponse
    {
        abort_unless($provider->hasAccounts(), 404);

        $connection = Connection::for($provider);
        $accounts = collect($connection->accounts());

        abort_unless($accounts->contains('id', $account), 404);

        $validated = $request->validateWithBag("rename_{$account}", [
            'name' => ['required', 'string', 'max:100', Rule::notIn($accounts->where('id', '!=', $account)->pluck('name')->all())],
        ], ['name.not_in' => 'This name is already in use.']);

        $connection->fill(['credentials' => [
            ...$connection->credentials,
            'accounts' => $accounts->map(fn (array $saved) => $saved['id'] === $account ? [...$saved, 'name' => trim($validated['name'])] : $saved)->all(),
        ]])->save();

        return redirect()->to(route('settings.edit').'#'.$provider->value)->with('success', "{$provider->label()}: ".ucfirst($provider->accountLabel()).' renamed.');
    }

    public function destroyAccount(Provider $provider, string $account): RedirectResponse
    {
        abort_unless($provider->hasAccounts(), 404);

        $connection = Connection::for($provider);
        $credentials = $connection->credentials ?? [];

        $credentials['accounts'] = array_values(array_filter(
            $credentials['accounts'] ?? [],
            fn (array $saved) => $saved['id'] !== $account,
        ));

        $connection->fill(['credentials' => $credentials, 'status' => 'untested', 'status_message' => null])->save();

        // What was read with the removed token can no longer be changed with it.
        if ($provider === Provider::Hetzner) {
            Server::query()->where('hetzner_project', $account)->update(['hetzner_id' => null, 'hetzner_project' => null]);
        } else {
            DnsRecord::query()->where('provider', $provider)->where('account', $account)->delete();
        }

        return redirect()->to(route('settings.edit').'#'.$provider->value)->with('success', "{$provider->label()}: ".ucfirst($provider->accountLabel()).' removed.');
    }

    public function test(Provider $provider): RedirectResponse
    {
        return $this->check(Connection::for($provider));
    }

    /**
     * Try the saved credentials against the API and store the outcome.
     */
    private function check(Connection $connection): RedirectResponse
    {
        $provider = $connection->provider;

        /** @var class-string<ApiClient> $client */
        $client = match ($provider) {
            Provider::SpinupWp => SpinupWpClient::class,
            Provider::Forge => ForgeClient::class,
            Provider::Hetzner => HetznerClient::class,
            Provider::Bunny => BunnyClient::class,
            Provider::Cloudflare => CloudflareClient::class,
            Provider::Vito => VitoClient::class,
        };

        try {
            $message = $client::make()->test();
            $connection->fill(['status' => 'ok', 'status_message' => $message, 'last_checked_at' => now()])->save();
        } catch (Throwable $exception) {
            $message = ApiError::describe($exception);
            $connection->fill(['status' => 'failed', 'status_message' => $message, 'last_checked_at' => now()])->save();
        }

        return redirect()
            ->to(route('settings.edit').'#'.$provider->value)
            ->with($connection->status === 'ok' ? 'success' : 'error', "{$provider->label()}: {$message}");
    }
}
