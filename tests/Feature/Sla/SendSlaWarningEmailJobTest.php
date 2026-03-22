<?php

use App\Enums\TicketStatus;
use App\Jobs\SendSlaWarningEmailJob;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\User;
use App\Services\PostmarkService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::fake(['*' => Http::response(['ok' => true])]);

    $this->organization = Organization::factory()->create();
    $this->inbox = Inbox::factory()->for($this->organization)->create([
        'email_address' => 'support@test.com',
    ]);
    $this->user = User::factory()->create(['email' => 'agent@test.com']);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->for($this->organization)->create();
    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->organization->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_deadline' => now()->addMinutes(15),
        'sla_breached' => false,
        'status' => TicketStatus::New,
    ]);
});

function runWarningJob(Ticket $ticket): void
{
    (new SendSlaWarningEmailJob($ticket->id))->handle(
        app(PostmarkService::class),
    );
}

test('sends warning email to all inbox members', function () {
    $secondUser = User::factory()->create(['email' => 'agent2@test.com']);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $secondUser->id]);

    runWarningJob($this->ticket);

    Http::assertSentCount(2);
});

test('skips sending when ticket is already breached', function () {
    $this->ticket->update(['sla_breached' => true]);

    runWarningJob($this->ticket);

    Http::assertNothingSent();
});

test('skips sending when ticket is resolved', function () {
    $this->ticket->update(['status' => TicketStatus::Resolved]);

    runWarningJob($this->ticket);

    Http::assertNothingSent();
});

test('skips sending when ticket has no sla_deadline', function () {
    $this->ticket->update(['sla_deadline' => null]);

    runWarningJob($this->ticket);

    Http::assertNothingSent();
});
