<?php

namespace App\Models;

use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'domain', 'additional_domains', 'origin_server_id', 'current_server_id', 'target_server_id', 'spinupwp_id', 'forge_id', 'database_name',
    'vito_id', 'site_user', 'php_version', 'public_folder', 'is_wordpress', 'https_enabled', 'page_cache_enabled',
])]
class Site extends Model
{
    /** @use HasFactory<SiteFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Server, $this>
     */
    public function originServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'origin_server_id');
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function currentServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'current_server_id');
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function targetServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'target_server_id');
    }

    /**
     * Every hostname the site answers to.
     *
     * @return list<string>
     */
    public function hostnames(): array
    {
        return array_values(array_unique([$this->domain, ...($this->additional_domains ?? [])]));
    }

    /**
     * The system user and database name used for the site on a target server.
     */
    public function systemUser(): string
    {
        // Forge runs all sites of a server as the user "forge". On Vito every site gets a user of its own, named
        // after its domain.
        $user = str($this->site_user && $this->site_user !== 'forge' ? $this->site_user : $this->domain)->lower()->replaceMatches('/[^a-z0-9_]/', '')->limit(30, '');

        return $user->match('/^[a-z_]/')->isEmpty() ? $user->prepend('s_')->limit(30, '')->toString() : $user->toString();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'additional_domains' => 'array',
            'is_wordpress' => 'boolean',
            'https_enabled' => 'boolean',
            'page_cache_enabled' => 'boolean',
        ];
    }
}
