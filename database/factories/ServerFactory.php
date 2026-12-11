<?php

namespace Database\Factories;

use App\Enums\Panel;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Server>
 */
class ServerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'web-'.fake()->unique()->numerify('###'),
            'ip_address' => fake()->unique()->ipv4(),
            'panel' => Panel::SpinupWp,
            'spinupwp_id' => fake()->unique()->numberBetween(1, 99999),
            'hetzner_id' => fake()->unique()->numberBetween(1, 99999),
            'ubuntu_version' => '20.04',
            'disk_total' => 80_000_000_000,
            'disk_used' => 20_000_000_000,
        ];
    }

    public function onVito(): static
    {
        return $this->state(fn () => [
            'panel' => Panel::Vito,
            'spinupwp_id' => null,
            'vito_id' => fake()->unique()->numberBetween(1, 99999),
            'vito_project_id' => 3,
            'ubuntu_version' => '24.04',
        ]);
    }
}
