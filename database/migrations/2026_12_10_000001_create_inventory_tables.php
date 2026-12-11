<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('ip_address')->unique();
            $table->string('ipv6_network')->nullable();
            $table->unsignedSmallInteger('ssh_port')->default(22);
            $table->string('panel')->default('spinupwp')->index();
            $table->unsignedBigInteger('spinupwp_id')->nullable()->index();
            $table->unsignedBigInteger('hetzner_id')->nullable()->index();
            $table->unsignedBigInteger('vito_id')->nullable()->index();
            $table->string('vito_status')->nullable();
            $table->string('ubuntu_version')->nullable();
            $table->string('size')->nullable();
            $table->string('region')->nullable();
            $table->unsignedBigInteger('disk_total')->nullable();
            $table->unsignedBigInteger('disk_used')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->timestamps();
        });

        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->string('domain')->unique();
            $table->json('additional_domains')->nullable();
            $table->foreignId('origin_server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignId('current_server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignId('target_server_id')->nullable()->constrained('servers')->nullOnDelete();
            $table->unsignedBigInteger('spinupwp_id')->nullable()->index();
            $table->unsignedBigInteger('vito_id')->nullable()->index();
            $table->string('site_user')->nullable();
            $table->string('php_version')->nullable();
            $table->string('public_folder')->default('/');
            $table->boolean('is_wordpress')->default(true);
            $table->boolean('https_enabled')->default(true);
            $table->boolean('page_cache_enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('dns_records', function (Blueprint $table) {
            $table->id();
            $table->string('provider')->index();
            $table->string('zone_id');
            $table->string('zone_domain');
            $table->string('record_id');
            $table->string('type');
            $table->string('name')->nullable();
            $table->string('fqdn')->index();
            $table->string('value')->index();
            $table->unsignedInteger('ttl')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'zone_id', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dns_records');
        Schema::dropIfExists('sites');
        Schema::dropIfExists('servers');
    }
};
