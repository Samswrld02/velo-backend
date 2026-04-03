<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\SavedView;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedView>
 */
class SavedViewFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'organization_id' => Organization::factory(),
            'name' => fake()->words(3, true),
            'filter_config' => ['status' => ['new']],
            'is_default' => false,
            'is_shared' => false,
            'default_inbox_id' => null,
        ];
    }

    public function shared(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_shared' => true,
        ]);
    }

    public function default(?string $inboxId = null): static
    {
        return $this->state(fn (array $attributes) => [
            'is_default' => true,
            'default_inbox_id' => $inboxId,
        ]);
    }
}
