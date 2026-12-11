<?php

namespace Database\Factories;

use App\Models\Server;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Site>
 */
class SiteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'domain' => fake()->unique()->domainName(),
            'additional_domains' => [],
            'origin_server_id' => Server::factory(),
            'current_server_id' => fn (array $attributes) => $attributes['origin_server_id'],
            'spinupwp_id' => fake()->unique()->numberBetween(1, 99999),
            'site_user' => fake()->unique()->lexify('user????'),
            'php_version' => '8.3',
        ];
    }

    public function on(Server $server): static
    {
        return $this->state(fn () => ['origin_server_id' => $server->id, 'current_server_id' => $server->id]);
    }
}
