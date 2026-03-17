<?php

namespace Database\Factories;

use App\Models\Inbox;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Inbox>
 */
class InboxFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->words(2, true).' Inbox',
            'email_address' => fake()->unique()->safeEmail(),
            'connection_type' => 'dns',
            'is_active' => true,
        ];
    }

    public function gmail(): static
    {
        return $this->state(fn (array $attributes) => [
            'connection_type' => 'gmail',
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
