<?php

use App\Enums\AppRole;
use App\Enums\TicketStatus;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
});

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/export/tickets')
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets')
        ->assertStatus(422);
});

test('authenticated org member receives CSV download', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=utf-8')
        ->assertDownload();
});

test('CSV starts with UTF-8 BOM', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect(str_starts_with($content, "\xEF\xBB\xBF"))->toBeTrue();
});

test('CSV includes Dutch column headers', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    $firstLine = explode("\n", $content)[0];

    expect($firstLine)
        ->toContain('Ticket #')
        ->toContain('Onderwerp')
        ->toContain('Status')
        ->toContain('Prioriteit')
        ->toContain('Aanvrager naam')
        ->toContain('Medewerkers')
        ->toContain('SLA geschonden');
});

test('ticket data appears in CSV output', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Test ticket export',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)
        ->toContain('Test ticket export')
        ->toContain((string) $ticket->ticket_number);
});

test('filter by status returns only matching tickets', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'New ticket',
        'status' => TicketStatus::New,
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Closed ticket',
        'status' => TicketStatus::Closed,
        'closed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets?filter[status]=new', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)
        ->toContain('New ticket')
        ->not->toContain('Closed ticket');
});

test('filter by inbox_id scopes to that inbox', function () {
    $otherInbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $otherInbox->id, 'user_id' => $this->user->id]);

    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Inbox A ticket',
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Inbox B ticket',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/export/tickets?filter[inbox_id]={$this->inbox->id}", ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)
        ->toContain('Inbox A ticket')
        ->not->toContain('Inbox B ticket');
});

test('cross-org isolation: tickets from another org do not appear', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'My org ticket',
    ]);
    Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
        'subject' => 'Other org ticket',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)
        ->toContain('My org ticket')
        ->not->toContain('Other org ticket');
});

test('assignee names appear in Medewerkers column', function () {
    $assignee = User::factory()->create(['name' => 'Jan de Vries']);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $assignee->id]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $assignee->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)->toContain('Jan de Vries');
});

test('formula injection: subject starting with = is prefixed with tab', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => '=SUM(A1:A10)',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)->toContain("\t=SUM(A1:A10)");
});

test('formula injection: subject starting with plus is prefixed with tab', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => '+1 234 567 890',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)->toContain("\t+1 234 567 890");
});

test('formula injection: subject starting with minus is prefixed with tab', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => '-1+cmd|',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)->toContain("\t-1+cmd|");
});

test('formula injection: subject starting with at-sign is prefixed with tab', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => '@user mention',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)->toContain("\t@user mention");
});

test('tags appear as comma-separated names', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'tags' => ['billing', 'urgent'],
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)->toContain('billing, urgent');
});

test('SLA breached shows Ja/Nee', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_breached' => true,
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_breached' => false,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/export/tickets', ['X-Organization-Id' => $this->org->id]);

    $content = $response->streamedContent();
    expect($content)->toContain('Ja')->toContain('Nee');
});
