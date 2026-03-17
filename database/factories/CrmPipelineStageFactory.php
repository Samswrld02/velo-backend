<?php

namespace Database\Factories;

use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CrmPipelineStage>
 */
class CrmPipelineStageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pipeline_id' => CrmPipeline::factory(),
            'name' => fake()->word(),
            'color' => fake()->hexColor(),
            'order_index' => 0,
            'is_won' => false,
            'is_lost' => false,
        ];
    }

    public function won(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_won' => true,
        ]);
    }

    public function lost(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_lost' => true,
        ]);
    }
}
