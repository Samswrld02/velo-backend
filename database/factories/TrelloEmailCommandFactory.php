<?php

namespace Database\Factories;

use App\Models\Contact;
use App\Models\TrelloEmailCommand;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TrelloEmailCommand>
 */
class TrelloEmailCommandFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'trigger_pattern' => fake()->word(),
            'action_type' => 'create_card',
            'trello_list_id' => fake()->uuid(),
            'trello_list_name' => fake()->words(2, true),
            'card_title_template' => '{subject}',
            'card_description_template' => 'Ticket #{ticket_number}: {body}',
            'is_active' => true,
            'created_by' => User::factory(),
        ];
    }
}
