<?php

namespace App\Services\Clients;

use App\Enums\Provider;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

class CloudflareClient extends ApiClient implements DnsClient
{
    public static function provider(): Provider
    {
        return Provider::Cloudflare;
    }

    public function test(): string
    {
        $lines = [];

        foreach ($this->connection->accounts() as $account) {
            $count = $this->request($account['token'])->get('zones', ['per_page' => 5])->json('result_info.total_count', 0);
            $lines[] = "{$account['name']}: {$count} zones";
        }

        return 'Connected. '.implode(', ', $lines).'.';
    }

    public function records(): array
    {
        $records = [];

        foreach ($this->connection->accounts() as $account) {
            foreach ($this->paginate($account['token'], 'zones') as $zone) {
                foreach ($this->paginate($account['token'], "zones/{$zone['id']}/dns_records") as $record) {
                    if (! in_array($record['type'], ['A', 'AAAA', 'CNAME'], true)) {
                        continue;
                    }

                    $fqdn = strtolower($record['name']);

                    $records[] = [
                        'account' => $account['id'],
                        'zone_id' => $zone['id'],
                        'zone_domain' => $zone['name'],
                        'record_id' => $record['id'],
                        'type' => $record['type'],
                        'name' => $fqdn === $zone['name'] ? '' : substr($fqdn, 0, -strlen($zone['name']) - 1),
                        'fqdn' => $fqdn,
                        'value' => (string) $record['content'],
                        'ttl' => $record['ttl'] ?? null,
                    ];
                }
            }
        }

        return $records;
    }

    public function updateRecordValue(array $record, string $value): void
    {
        $account = collect($this->connection->accounts())->firstWhere('id', $record['account'])
            ?? throw new RuntimeException('The Cloudflare account of this record is not connected any more.');

        $this->request($account['token'])->patch("zones/{$record['zone_id']}/dns_records/{$record['record_id']}", ['content' => $value]);
    }

    public function addTxtRecord(string $fqdn, string $value): array
    {
        foreach ($this->connection->accounts() as $account) {
            $zone = collect($this->paginate($account['token'], 'zones'))
                ->filter(fn (array $zone) => $fqdn === $zone['name'] || str_ends_with($fqdn, '.'.$zone['name']))
                ->sortByDesc(fn (array $zone) => strlen($zone['name']))
                ->first();

            if ($zone !== null) {
                $id = $this->request($account['token'])
                    ->post("zones/{$zone['id']}/dns_records", ['type' => 'TXT', 'name' => $fqdn, 'content' => $value, 'ttl' => 60])
                    ->json('result.id');

                return ['account' => $account['id'], 'zone_id' => $zone['id'], 'record_id' => (string) $id];
            }
        }

        throw new RuntimeException("No Cloudflare zone holds {$fqdn}.");
    }

    public function deleteRecord(array $record): void
    {
        $account = collect($this->connection->accounts())->firstWhere('id', $record['account'])
            ?? throw new RuntimeException('The Cloudflare account of this record is not connected any more.');

        $this->request($account['token'])->delete("zones/{$record['zone_id']}/dns_records/{$record['record_id']}");
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function paginate(string $token, string $path): array
    {
        $items = [];
        $page = 1;

        do {
            $response = $this->request($token)->get($path, ['per_page' => 100, 'page' => $page]);
            $items = [...$items, ...$response->json('result', [])];
        } while ($page++ < $response->json('result_info.total_pages', 1) && $page <= 200);

        return $items;
    }

    private function request(string $token): PendingRequest
    {
        return $this->http('https://api.cloudflare.com/client/v4')->withToken($token);
    }
}
