<?php

namespace App\Services\Clients;

use App\Enums\Provider;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

class BunnyClient extends ApiClient implements DnsClient
{
    /**
     * The numeric record types of the bunny.net API that matter for moving sites.
     */
    public const array TYPES = [0 => 'A', 1 => 'AAAA', 2 => 'CNAME'];

    private const int NS = 12;

    public static function provider(): Provider
    {
        return Provider::Bunny;
    }

    public function test(): string
    {
        $lines = [];

        foreach ($this->connection->accounts() as $account) {
            $count = $this->request($account['token'])->get('dnszone', ['page' => 1, 'perPage' => 5])->json('TotalItems', 0);
            $lines[] = "{$account['name']}: {$count} zones";
        }

        return 'Connected. '.implode(', ', $lines).'.';
    }

    public function records(): array
    {
        $records = [];

        foreach ($this->connection->accounts() as $account) {
            foreach ($this->zones($account['token']) as $zone) {
                foreach ($zone['Records'] ?? [] as $record) {
                    $type = self::TYPES[$record['Type']] ?? null;

                    if ($type === null) {
                        continue;
                    }

                    $name = (string) ($record['Name'] ?? '');

                    $records[] = [
                        'account' => $account['id'],
                        'zone_id' => (string) $zone['Id'],
                        'zone_domain' => $zone['Domain'],
                        'record_id' => (string) $record['Id'],
                        'type' => $type,
                        'name' => $name,
                        'fqdn' => strtolower($name === '' ? $zone['Domain'] : "{$name}.{$zone['Domain']}"),
                        'value' => (string) $record['Value'],
                        'ttl' => $record['Ttl'] ?? null,
                    ];
                }
            }
        }

        return $records;
    }

    public function updateRecordValue(array $record, string $value): void
    {
        $account = collect($this->connection->accounts())->firstWhere('id', $record['account'])
            ?? throw new RuntimeException('The bunny.net account of this record is not connected any more.');

        $this->request($account['token'])->post("dnszone/{$record['zone_id']}/records/{$record['record_id']}", [
            'Id' => (int) $record['record_id'],
            'Value' => $value,
        ]);
    }

    /**
     * Add a TXT record to the zone of the given domain and return what is needed to delete it again.
     *
     * @return array{account: string, zone_id: string, record_id: string}
     */
    public function addTxtRecord(string $fqdn, string $value): array
    {
        foreach ($this->connection->accounts() as $account) {
            $zone = collect($this->zones($account['token']))
                ->filter(fn (array $zone) => $fqdn === $zone['Domain'] || str_ends_with($fqdn, '.'.$zone['Domain']))
                ->sortByDesc(fn (array $zone) => strlen($zone['Domain']))
                ->first();

            if ($zone !== null) {
                $name = rtrim(substr($fqdn, 0, -strlen($zone['Domain'])), '.');
                $this->request($account['token'])->put("dnszone/{$zone['Id']}/records", ['Type' => 3, 'Name' => $name, 'Value' => $value, 'Ttl' => 60]);

                // The answer of bunny.net does not reliably carry the ID of the new record, so it is looked up.
                $record = collect($this->request($account['token'])->get("dnszone/{$zone['Id']}")->json('Records', []))
                    ->first(fn (array $record) => $record['Type'] === 3 && $record['Name'] === $name && $record['Value'] === $value)
                    ?? throw new RuntimeException("The TXT record for {$fqdn} was not created at bunny.net.");

                return ['account' => $account['id'], 'zone_id' => (string) $zone['Id'], 'record_id' => (string) $record['Id']];
            }
        }

        throw new RuntimeException("No bunny.net zone holds {$fqdn}.");
    }

    /**
     * Hand a name to a nameserver of one's own. Returns what deleteRecord() needs, or null when it was handed over
     * already.
     *
     * @return array{account: string, zone_id: string, record_id: string}|null
     */
    public function delegate(string $fqdn, string $nameserver): ?array
    {
        foreach ($this->connection->accounts() as $account) {
            $zone = collect($this->zones($account['token']))
                ->filter(fn (array $zone) => str_ends_with($fqdn, '.'.$zone['Domain']))
                ->sortByDesc(fn (array $zone) => strlen($zone['Domain']))
                ->first();

            if ($zone === null) {
                continue;
            }

            $name = substr($fqdn, 0, -strlen($zone['Domain']) - 1);
            $there = fn () => collect($this->request($account['token'])->get("dnszone/{$zone['Id']}")->json('Records', []))->where('Name', $name);
            $records = $there();

            if ($records->contains(fn (array $record) => $record['Type'] === self::NS && $record['Value'] === $nameserver)) {
                return null;
            }

            if ($records->isNotEmpty()) {
                throw new RuntimeException("{$fqdn} has a record at bunny.net already. It has to go before the name can be handed to the server.");
            }

            $this->request($account['token'])->put("dnszone/{$zone['Id']}/records", ['Type' => self::NS, 'Name' => $name, 'Value' => $nameserver, 'Ttl' => 300]);
            $record = $there()->firstWhere('Type', self::NS) ?? throw new RuntimeException("The NS record for {$fqdn} was not created at bunny.net.");

            return ['account' => $account['id'], 'zone_id' => (string) $zone['Id'], 'record_id' => (string) $record['Id']];
        }

        throw new RuntimeException("No bunny.net zone holds {$fqdn}.");
    }

    /**
     * Delete a record that was returned by records().
     *
     * @param  array{account: string, zone_id: string, record_id: string}  $record
     */
    public function deleteRecord(array $record): void
    {
        $account = collect($this->connection->accounts())->firstWhere('id', $record['account'])
            ?? throw new RuntimeException('The bunny.net account of this record is not connected any more.');

        $this->request($account['token'])->delete("dnszone/{$record['zone_id']}/records/{$record['record_id']}");
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function zones(string $token): array
    {
        $zones = [];
        $page = 1;

        do {
            $response = $this->request($token)->get('dnszone', ['page' => $page++, 'perPage' => 1000]);
            $zones = [...$zones, ...$response->json('Items', [])];
        } while ($response->json('HasMoreItems') === true && $page <= 50);

        return $zones;
    }

    private function request(string $token): PendingRequest
    {
        return $this->http('https://api.bunny.net')->withHeaders(['AccessKey' => $token]);
    }
}
