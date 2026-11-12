<?php

namespace Database\Factories;

use App\Models\DiscordGuild;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiscordGuild>
 */
class DiscordGuildFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'guild_id' => (string) fake()->unique()->numerify('##################'),
            'name' => fake()->company(),
            'channel_id' => (string) fake()->unique()->numerify('##################'),
            'channel_name' => fake()->word(),
            'linked_by_provider_id' => null,
        ];
    }
}
