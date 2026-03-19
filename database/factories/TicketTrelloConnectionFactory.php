<?php

namespace Database\Factories;

use App\Models\Ticket;
use App\Models\TicketTrelloConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TicketTrelloConnection>
 */
class TicketTrelloConnectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'board_id' => fake()->uuid(),
            'board_name' => fake()->words(3, true),
            'board_url' => fake()->url(),
            'card_id' => fake()->uuid(),
            'card_url' => fake()->url(),
            'created_by' => User::factory(),
        ];
    }
}
