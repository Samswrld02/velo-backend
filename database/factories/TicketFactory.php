<?php

namespace Database\Factories;

use App\Enums\TicketChannel;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ticket>
 */
class TicketFactory extends Factory
{
    private static int $ticketNumber = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $organization = Organization::factory();

        return [
            'ticket_number' => self::$ticketNumber++,
            'organization_id' => $organization,
            'inbox_id' => Inbox::factory()->for($organization),
            'requester_id' => Contact::factory()->for($organization),
            'subject' => fake()->sentence(),
            'description' => fake()->paragraph(),
            'status' => TicketStatus::New,
            'priority' => TicketPriority::Normal,
            'type' => TicketType::Incident,
            'channel' => TicketChannel::Portal,
            'tags' => [],
        ];
    }

    public function withStatus(TicketStatus $status): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => $status,
        ]);
    }

    public function withPriority(TicketPriority $priority): static
    {
        return $this->state(fn (array $attributes) => [
            'priority' => $priority,
        ]);
    }
}
