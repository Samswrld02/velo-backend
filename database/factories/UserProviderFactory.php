<?php

namespace Database\Factories;

use App\Enums\SocialProvider;
use App\Models\User;
use App\Models\UserProvider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserProvider>
 */
class UserProviderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => SocialProvider::Discord,
            'provider_user_id' => (string) fake()->unique()->numerify('##################'),
            'nickname' => fake()->userName(),
            'avatar' => fake()->imageUrl(),
        ];
    }

    public function discord(): static
    {
        return $this->state(fn (array $attributes) => [
            'provider' => SocialProvider::Discord,
        ]);
    }
}
