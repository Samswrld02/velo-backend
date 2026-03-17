<?php

namespace Database\Factories;

use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CrmDeal>
 */
class CrmDealFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'pipeline_id' => CrmPipeline::factory(),
            'stage_id' => CrmPipelineStage::factory(),
            'title' => fake()->sentence(3),
            'value' => fake()->randomFloat(2, 100, 50000),
            'currency' => 'EUR',
            'probability' => fake()->numberBetween(10, 90),
            'rotting_days' => 14,
        ];
    }
}
