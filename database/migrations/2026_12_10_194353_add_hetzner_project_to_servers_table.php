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
        Schema::table('servers', function (Blueprint $table) {
            $table->string('hetzner_project')->nullable()->after('hetzner_id');
        });

        // A single token saved before several projects were supported becomes the first project.
        $connection = Connection::for(Provider::Hetzner);
        $credentials = $connection->credentials ?? [];

        if ($connection->exists && filled($credentials['token'] ?? null)) {
            $credentials['accounts'] = [['id' => Str::lower(Str::random(8)), 'name' => 'Default', 'token' => $credentials['token']]];
            unset($credentials['token']);

            $connection->fill(['credentials' => $credentials])->save();
        }
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('hetzner_project');
        });
    }
};
