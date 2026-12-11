<?php

namespace App\Services\Clients;

interface DnsClient
{
    /**
     * The A, AAAA and CNAME records of all zones of all accounts as flat rows.
     *
     * @return list<array{account: string, zone_id: string, zone_domain: string, record_id: string, type: string, name: string, fqdn: string, value: string, ttl: ?int}>
     */
    public function records(): array;

    /**
     * Change the value of a record that was returned by records().
     *
     * @param  array{account: string, zone_id: string, record_id: string}  $record
     */
    public function updateRecordValue(array $record, string $value): void;

    /**
     * Add a TXT record and return what deleteRecord() needs to remove it again.
     *
     * @return array{account: string, zone_id: string, record_id: string}
     */
    public function addTxtRecord(string $fqdn, string $value): array;

    /**
     * @param  array{account: string, zone_id: string, record_id: string}  $record
     */
    public function deleteRecord(array $record): void;
}
