<?php

namespace Database\Factories;

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TicketMessage>
 */
class TicketMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'author_type' => MessageAuthorType::Contact,
            'author_id' => fake()->uuid(),
            'visibility' => MessageVisibility::Public,
            'body' => fake()->paragraphs(2, true),
        ];
    }

    public function internal(): static
    {
        return $this->state(fn (array $attributes) => [
            'visibility' => MessageVisibility::Internal,
            'author_type' => MessageAuthorType::Agent,
        ]);
    }

    public function system(): static
    {
        return $this->state(fn (array $attributes) => [
            'author_type' => MessageAuthorType::System,
        ]);
    }
}
