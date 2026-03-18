<?php

namespace Database\Factories;

use App\Models\CronJob;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CronJob>
 */
class CronJobFactory extends Factory
{
    protected $model = CronJob::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'function_name' => fake()->unique()->slug(2, false),
            'interval_minutes' => 5,
            'is_active' => true,
            'last_run_at' => null,
            'next_run_at' => null,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
