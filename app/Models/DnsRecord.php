<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['provider', 'account', 'zone_id', 'zone_domain', 'record_id', 'type', 'name', 'fqdn', 'value', 'ttl'])]
class DnsRecord extends Model {}
