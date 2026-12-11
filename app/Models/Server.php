<?php

namespace App\Models;

use App\Enums\Panel;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name', 'ip_address', 'ipv6_network', 'ssh_port', 'panel', 'spinupwp_id', 'forge_id', 'forge_organization', 'hetzner_id', 'hetzner_project', 'vito_id', 'vito_project_id',
    'vito_status', 'ubuntu_version', 'database_server', 'has_redis', 'size', 'region', 'disk_total', 'disk_used', 'is_demo', 'hosted_at_hetzner',
])]
class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory;

    /**
     * @return HasMany<Site, $this>
     */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class, 'current_server_id');
    }

    /**
     * @return HasMany<Site, $this>
     */
    public function originalSites(): HasMany
    {
        return $this->hasMany(Site::class, 'origin_server_id');
    }

    /**
     * The address AAAA records should point at, derived from the Hetzner /64 network.
     */
    public function ipv6Address(): ?string
    {
        if (blank($this->ipv6_network)) {
            return null;
        }

        return str($this->ipv6_network)->before('/')->rtrim(':')->append('::1')->toString();
    }

    public function ownsIpv6(string $address): bool
    {
        if (blank($this->ipv6_network)) {
            return false;
        }

        $prefix = str($this->ipv6_network)->before('/')->rtrim(':')->lower()->append(':')->toString();

        return str_starts_with(strtolower($address), $prefix);
    }

    public function diskUsedPercent(): ?int
    {
        return $this->disk_total ? (int) round($this->disk_used / $this->disk_total * 100) : null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hosted_at_hetzner' => 'boolean',
            'panel' => Panel::class,
            'ssh_port' => 'integer',
            'is_demo' => 'boolean',
            'has_redis' => 'boolean',
        ];
    }
}
