<?php

namespace Database\Factories;

use App\Models\Inbox;
use App\Models\InboxAutomationRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InboxAutomationRule> */
class InboxAutomationRuleFactory extends Factory
{
    protected $model = InboxAutomationRule::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'inbox_id' => Inbox::factory(),
            'name' => fake()->sentence(3),
            'event_type' => 'ticket_created',
            'is_active' => true,
            'conditions' => [],
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_active' => false,
        ]);
    }

    public function forEvent(string $eventType): static
    {
        return $this->state(fn (array $attributes): array => [
            'event_type' => $eventType,
        ]);
    }

    public function scheduled(string $scheduleType, int $scheduleValue): static
    {
        return $this->state(fn (array $attributes): array => [
            'event_type' => null,
            'schedule_type' => $scheduleType,
            'schedule_value' => $scheduleValue,
        ]);
    }
}
