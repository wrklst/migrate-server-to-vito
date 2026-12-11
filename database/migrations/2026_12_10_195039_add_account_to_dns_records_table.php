<?php

use App\Enums\Provider;
use App\Models\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dns_records', function (Blueprint $table) {
            $table->string('account')->nullable()->after('provider');
        });

        // Hetzner, Cloudflare and bunny.net each hold a list of accounts now, every one with its own token.
        foreach ([Provider::Hetzner, Provider::Cloudflare, Provider::Bunny] as $provider) {
            $connection = Connection::for($provider);

            if (! $connection->exists) {
                continue;
            }

            $credentials = $connection->credentials ?? [];
            $credentials['accounts'] = $credentials['accounts'] ?? $credentials['projects'] ?? [];

            if (filled($credentials['token'] ?? null)) {
                $credentials['accounts'][] = ['id' => Str::lower(Str::random(8)), 'name' => 'Default', 'token' => $credentials['token']];
            }

            unset($credentials['projects'], $credentials['token']);

            $connection->fill(['credentials' => $credentials])->save();
        }
    }

    public function down(): void
    {
        Schema::table('dns_records', function (Blueprint $table) {
            $table->dropColumn('account');
        });
    }
};
