<?php

namespace Database\Factories;

use App\Models\EmailTemplate;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailTemplate>
 */
class EmailTemplateFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(3, true),
            'subject' => 'Re: Ticket #{ticket_number} - {subject}',
            'body_html' => '<p>'.fake()->paragraph().'</p>',
            'organization_id' => Organization::factory(),
            'available_variables' => [
                '{ticket_number}',
                '{subject}',
                '{requester_name}',
                '{organization_name}',
            ],
        ];
    }

    public function global(): static
    {
        return $this->state(fn (array $attributes) => [
            'organization_id' => null,
        ]);
    }
}
