<?php

namespace App\Services;

use App\Enums\Provider;
use App\Models\Connection;
use App\Services\Clients\BunnyClient;
use App\Services\Clients\CloudflareClient;
use App\Services\Clients\DnsClient;
use RuntimeException;

class Dns
{
    /**
     * The providers that can host DNS zones.
     *
     * @return list<Provider>
     */
    public static function providers(): array
    {
        return [Provider::Bunny, Provider::Cloudflare];
    }

    /**
     * Whether the provider actually serves the zone. A zone that was moved to another provider often stays
     * behind in the old account; its records answer nobody and must not hold a server back.
     * When the nameservers cannot be looked up, the zone counts as served, to stay on the safe side.
     */
    public static function isAuthoritative(string $provider, string $zone): bool
    {
        $nameservers = (self::$nameserverLookup ?? fn (string $zone) => array_column(@dns_get_record($zone, DNS_NS) ?: [], 'target'))($zone);

        if ($nameservers === []) {
            return true;
        }

        $suffix = ['bunny' => 'bunny.net', 'cloudflare' => 'cloudflare.com'][$provider] ?? null;

        return $suffix === null || collect($nameservers)->contains(fn (string $nameserver) => str_ends_with(strtolower(rtrim($nameserver, '.')), $suffix));
    }

    /** @var (callable(string): list<string>)|null Replaces the nameserver lookup in tests. */
    public static $nameserverLookup = null;

    public static function client(Provider $provider): DnsClient
    {
        return match ($provider) {
            Provider::Bunny => BunnyClient::make(),
            Provider::Cloudflare => CloudflareClient::make(),
        };
    }

    /**
     * The clients of the DNS providers that are connected.
     *
     * @return array<string, DnsClient> Keyed by provider.
     */
    public static function clients(): array
    {
        $clients = collect(self::providers())
            ->filter(fn (Provider $provider) => Connection::for($provider)->isConfigured())
            ->mapWithKeys(fn (Provider $provider) => [$provider->value => self::client($provider)])
            ->all();

        if ($clients === []) {
            throw new RuntimeException('No DNS provider is connected yet. Add bunny.net or Cloudflare in the settings.');
        }

        return $clients;
    }
}
