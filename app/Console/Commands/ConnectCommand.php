<?php

namespace App\Console\Commands;

use App\Enums\Provider;
use App\Models\Connection;
use App\Services\ApiError;
use App\Services\Clients\ApiClient;
use App\Services\Clients\BunnyClient;
use App\Services\Clients\CloudflareClient;
use App\Services\Clients\ForgeClient;
use App\Services\Clients\HetznerClient;
use App\Services\Clients\SpinupWpClient;
use App\Services\Clients\VitoClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

#[Signature('migrator:connect
    {provider : spinupwp, forge, hetzner, bunny, cloudflare or vito}
    {--set=* : A setting as key=value, such as url=https://vito.example.com or ssh_user=deploy}
    {--add-account= : Name of a Hetzner project or DNS account to add; its token is read from the MIGRATOR_TOKEN environment variable}
    {--rename-account= : Rename an account, as "Old name=New name"}
    {--remove-account= : Name of the account to remove}')]
#[Description('Change the settings of a connection and test it. Without options it only tests.')]
class ConnectCommand extends MigratorCommand
{
    protected function run_(): array
    {
        $provider = Provider::tryFrom($this->argument('provider'))
            ?? throw new InvalidArgumentException('Unknown provider. Use one of: '.implode(', ', array_column(Provider::cases(), 'value')));

        $connection = Connection::for($provider);
        $credentials = $connection->credentials ?? [];
        $fields = collect($provider->fields())->keyBy('key');

        foreach ($this->option('set') as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');

            if (! $fields->has($key)) {
                throw new InvalidArgumentException("{$provider->label()} has no setting \"{$key}\". Settings: ".$fields->keys()->implode(', '));
            }

            $credentials[$key] = $value === '' && ($fields[$key]['secret'] ?? false) ? ($credentials[$key] ?? null) : $value;
        }

        if ($provider->hasAccounts()) {
            $accounts = collect($credentials['accounts'] ?? []);

            if ($name = $this->option('add-account')) {
                $token = (string) getenv('MIGRATOR_TOKEN');

                if ($token === '' || $accounts->contains('name', $name)) {
                    throw new InvalidArgumentException($token === '' ? 'Pass the token in the MIGRATOR_TOKEN environment variable.' : "An account named \"{$name}\" exists already.");
                }

                $accounts->push(['id' => Str::lower(Str::random(8)), 'name' => $name, 'token' => $token]);
            }

            if ($rename = $this->option('rename-account')) {
                [$old, $new] = array_pad(explode('=', $rename, 2), 2, '');

                if (! $accounts->contains('name', $old) || $new === '' || $accounts->contains('name', $new)) {
                    throw new InvalidArgumentException("Cannot rename \"{$old}\" to \"{$new}\". Accounts: ".$accounts->pluck('name')->implode(', '));
                }

                $accounts = $accounts->map(fn (array $account) => $account['name'] === $old ? [...$account, 'name' => $new] : $account);
            }

            if ($remove = $this->option('remove-account')) {
                $accounts = $accounts->reject(fn (array $account) => $account['name'] === $remove);
            }

            $credentials['accounts'] = $accounts->values()->all();
        } elseif ($this->option('add-account') || $this->option('rename-account') || $this->option('remove-account')) {
            throw new InvalidArgumentException("{$provider->label()} has a single token, not accounts.");
        }

        $connection->fill(['credentials' => $credentials])->save();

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
            $connection->fill(['status' => 'ok', 'status_message' => $client::make()->test(), 'last_checked_at' => now()])->save();
        } catch (Throwable $exception) {
            $connection->fill(['status' => 'failed', 'status_message' => ApiError::describe($exception), 'last_checked_at' => now()])->save();
        }

        return [
            'provider' => $provider->value,
            'status' => $connection->status,
            'message' => $connection->status_message,
            'settings' => $fields->reject(fn (array $field) => $field['secret'] ?? false)->map(fn (array $field) => $connection->value($field['key']))->all(),
            'secrets_saved' => $fields->filter(fn (array $field) => $field['secret'] ?? false)->map(fn (array $field) => filled($connection->value($field['key'])))->all(),
            'accounts' => array_column($connection->accounts(), 'name'),
        ];
    }
}
