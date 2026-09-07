<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\SlaPolicy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SlaPolicy>
 */
class SlaPolicyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->words(2, true).' SLA',
            'response_time_hours' => 8,
            'resolution_time_hours' => 48,
            'priority_overrides' => [],
            'is_active' => true,
            'business_hours_start' => null,
            'business_hours_end' => null,
            'working_days' => null,
        ];
    }

    public function withBusinessHours(): static
    {
        return $this->state(fn (array $attributes): array => [
            'business_hours_start' => '09:00',
            'business_hours_end' => '17:00',
            'working_days' => [1, 2, 3, 4, 5],
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_active' => false,
        ]);
    }

    public function withPriorityOverrides(): static
    {
        return $this->state(fn (array $attributes): array => [
            'priority_overrides' => [
                'critical' => ['resolution_time_hours' => 4, 'response_time_hours' => 1],
                'high' => ['resolution_time_hours' => 24, 'response_time_hours' => 4],
                'normal' => ['resolution_time_hours' => 48, 'response_time_hours' => 8],
                'low' => ['resolution_time_hours' => 72, 'response_time_hours' => 24],
            ],
        ]);
    }
}
