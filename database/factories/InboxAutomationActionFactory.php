<?php

namespace Database\Factories;

use App\Models\InboxAutomationAction;
use App\Models\InboxAutomationRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InboxAutomationAction> */
class InboxAutomationActionFactory extends Factory
{
    protected $model = InboxAutomationAction::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'rule_id' => InboxAutomationRule::factory(),
            'action_type' => 'send_email',
            'action_config' => [
                'to_email' => fake()->safeEmail(),
                'subject' => fake()->sentence(),
            ],
            'template_id' => null,
            'order_index' => 0,
        ];
    }

    public function withTemplate(string $templateId): static
    {
        return $this->state(fn (array $attributes): array => [
            'template_id' => $templateId,
        ]);
    }
}
