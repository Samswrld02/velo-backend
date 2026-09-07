<?php

use App\Enums\AppRole;
use App\Models\ActivityLog;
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

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// === Stats Endpoint ===

test('stats: unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/dashboard/stats', $this->headers)
        ->assertUnauthorized();
});

test('stats: missing org header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats')
        ->assertStatus(422);
});

test('stats: returns correct status counts', function () {
    Ticket::factory()->count(3)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'new',
    ]);
    Ticket::factory()->count(2)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'in_progress',
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'resolved',
        'resolved_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson([
            'new_count' => 3,
            'in_progress_count' => 2,
            'resolved_count' => 1,
            'closed_count' => 0,
        ]);
});

test('stats: returns null for avg response time when no tickets have first_response_at', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'first_response_at' => null,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson([
            'avg_response_time_hours' => null,
            'avg_resolution_time_hours' => null,
        ]);
});

test('stats: returns correct avg response time when data exists', function () {
    // Ticket with 2-hour response time
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'created_at' => now()->subHours(4),
        'first_response_at' => now()->subHours(2),
    ]);

    // Ticket with 4-hour response time
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'created_at' => now()->subHours(6),
        'first_response_at' => now()->subHours(2),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk();
    // Average of 2h and 4h = 3h
    expect($response->json('avg_response_time_hours'))->toEqual(3.0);
});

test('stats: excludes tickets from other orgs', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    Ticket::factory()->count(5)->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
        'status' => 'new',
    ]);

    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'new',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson(['new_count' => 1]);
});

test('stats: returns sla_breached_count', function () {
    Ticket::factory()->count(2)->create([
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
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson(['sla_breached_count' => 2]);
});

test('stats: returns sla_breaching_soon_count for tickets near SLA deadline', function () {
    // Breaching soon: deadline within 2 hours, not breached, open status
    Ticket::factory()->count(2)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_breached' => false,
        'sla_deadline' => now()->addHour(),
        'status' => 'new',
    ]);

    // Already breached — should NOT count
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_breached' => true,
        'sla_deadline' => now()->addMinutes(30),
        'status' => 'new',
    ]);

    // Deadline too far out — should NOT count
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_breached' => false,
        'sla_deadline' => now()->addHours(5),
        'status' => 'new',
    ]);

    // Resolved ticket — should NOT count
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_breached' => false,
        'sla_deadline' => now()->addHour(),
        'status' => 'resolved',
        'resolved_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson(['sla_breaching_soon_count' => 2]);
});

test('stats: returns sla_compliance_rate and sla_projected_compliance_rate', function () {
    // 10 tickets with SLA deadline, 2 breached, 3 breaching soon
    Ticket::factory()->count(5)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_breached' => false,
        'sla_deadline' => now()->addDays(3),
        'status' => 'new',
    ]);

    Ticket::factory()->count(2)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_breached' => true,
        'sla_deadline' => now()->subHour(),
        'status' => 'new',
    ]);

    Ticket::factory()->count(3)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_breached' => false,
        'sla_deadline' => now()->addHour(),
        'status' => 'in_progress',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk();
    // compliance = (10 - 2) / 10 * 100 = 80.0
    expect($response->json('sla_compliance_rate'))->toEqual(80.0);
    // projected = (10 - 2 - 3) / 10 * 100 = 50.0
    expect($response->json('sla_projected_compliance_rate'))->toEqual(50.0);
});

test('stats: returns null compliance rates when no tickets have SLA deadline', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'sla_deadline' => null,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson([
            'sla_compliance_rate' => null,
            'sla_projected_compliance_rate' => null,
        ]);
});

test('stats: sla_breaching_soon_count scoped to current org', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    // Other org ticket breaching soon — should NOT count
    Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
        'sla_breached' => false,
        'sla_deadline' => now()->addHour(),
        'status' => 'new',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson(['sla_breaching_soon_count' => 0]);
});

test('stats: this_week_count is org-scoped', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    // Other org ticket created this week — must NOT count
    Ticket::factory()->count(3)->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
        'created_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson(['this_week_count' => 0]);
});

test('stats: sla_breached_count is org-scoped', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    // Other org breached tickets — must NOT count
    Ticket::factory()->count(4)->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
        'sla_breached' => true,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson(['sla_breached_count' => 0]);
});

test('stats: returns this_week_count', function () {
    // This week
    Ticket::factory()->count(3)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'created_at' => now(),
    ]);
    // Last month
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'created_at' => now()->subMonth(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $response->assertOk()
        ->assertJson(['this_week_count' => 3]);
});

// === Trend Endpoint ===

test('trend: returns exactly 14 entries', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/trend', $this->headers);

    $response->assertOk()
        ->assertJsonCount(14);
});

test('trend: zero-fills days with no tickets', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/trend', $this->headers);

    $response->assertOk();
    $data = $response->json();

    foreach ($data as $day) {
        expect($day['created'])->toBe(0);
        expect($day['resolved'])->toBe(0);
    }
});

test('trend: correctly counts created and resolved tickets per day', function () {
    $today = now()->toDateString();

    Ticket::factory()->count(3)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'created_at' => now(),
    ]);

    Ticket::factory()->count(2)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'created_at' => now()->subDays(2),
        'resolved_at' => now(),
        'status' => 'resolved',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/trend', $this->headers);

    $response->assertOk();
    $data = collect($response->json());

    $todayEntry = $data->firstWhere('date', $today);
    expect($todayEntry['created'])->toBe(3);
    expect($todayEntry['resolved'])->toBe(2);
});

test('trend: excludes data from other orgs', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    Ticket::factory()->count(5)->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
        'created_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/trend', $this->headers);

    $response->assertOk();
    $data = collect($response->json());
    $todayEntry = $data->firstWhere('date', now()->toDateString());
    expect($todayEntry['created'])->toBe(0);
});

// === Agent Stats Endpoint ===

test('agent-stats: returns one entry per assignee', function () {
    $agent1 = User::factory()->create(['name' => 'Agent Één']);
    $agent2 = User::factory()->create(['name' => 'Agent Twee']);

    $ticket1 = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'resolved',
        'created_at' => now()->subHours(2),
        'first_response_at' => now()->subHour(),
    ]);

    $ticket2 = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'new',
    ]);

    TicketAssignee::create(['ticket_id' => $ticket1->id, 'user_id' => $agent1->id]);
    TicketAssignee::create(['ticket_id' => $ticket2->id, 'user_id' => $agent1->id]);
    TicketAssignee::create(['ticket_id' => $ticket1->id, 'user_id' => $agent2->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/agent-stats', $this->headers);

    $response->assertOk()
        ->assertJsonCount(2);

    $data = collect($response->json());
    $agent1Stats = $data->firstWhere('agent_id', $agent1->id);
    expect($agent1Stats['assigned_count'])->toBe(2);
    expect($agent1Stats['resolved_count'])->toBe(1);
    expect($agent1Stats['agent_name'])->toBe('Agent Één');
    expect($agent1Stats['avg_response_time_hours'])->toEqual(1.0);
});

test('agent-stats: returns null avg_response_time_hours when no responses', function () {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'first_response_at' => null,
    ]);
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $agent->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/agent-stats', $this->headers);

    $response->assertOk();
    $data = collect($response->json());
    $agentStats = $data->firstWhere('agent_id', $agent->id);
    expect($agentStats['avg_response_time_hours'])->toBeNull();
});

test('agent-stats: excludes assignees from other orgs', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    $otherAgent = User::factory()->create();
    TicketAssignee::create(['ticket_id' => $otherTicket->id, 'user_id' => $otherAgent->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/agent-stats', $this->headers);

    $response->assertOk()
        ->assertJsonCount(0);
});

test('agent-stats: returns empty array when no assignments', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/agent-stats', $this->headers);

    $response->assertOk()
        ->assertExactJson([]);
});

// === Activity Feed Endpoint ===

test('activity-feed: returns max 30 entries', function () {
    for ($i = 0; $i < 35; $i++) {
        ActivityLog::create([
            'organization_id' => $this->org->id,
            'event_type' => 'status_changed',
            'actor_name' => 'Test User',
            'ticket_number' => $i + 1,
            'ticket_subject' => "Ticket $i",
            'details' => ['old_value' => 'Nieuw', 'new_value' => 'In behandeling'],
        ]);
    }

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/activity-feed', $this->headers);

    $response->assertOk()
        ->assertJsonCount(30);
});

test('activity-feed: ordered by created_at descending', function () {
    $older = ActivityLog::create([
        'organization_id' => $this->org->id,
        'event_type' => 'status_changed',
        'actor_name' => 'User A',
        'ticket_number' => 1,
        'ticket_subject' => 'Older',
        'details' => [],
        'created_at' => now()->subHour(),
    ]);

    $newer = ActivityLog::create([
        'organization_id' => $this->org->id,
        'event_type' => 'priority_changed',
        'actor_name' => 'User B',
        'ticket_number' => 2,
        'ticket_subject' => 'Newer',
        'details' => [],
        'created_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/activity-feed', $this->headers);

    $response->assertOk();
    $data = $response->json();
    expect($data[0]['id'])->toBe($newer->id);
    expect($data[1]['id'])->toBe($older->id);
});

test('activity-feed: excludes other orgs', function () {
    $otherOrg = Organization::factory()->create();

    ActivityLog::create([
        'organization_id' => $otherOrg->id,
        'event_type' => 'status_changed',
        'actor_name' => 'Other User',
        'ticket_number' => 1,
        'ticket_subject' => 'Other org ticket',
        'details' => [],
    ]);

    ActivityLog::create([
        'organization_id' => $this->org->id,
        'event_type' => 'tag_added',
        'actor_name' => 'My User',
        'ticket_number' => 2,
        'ticket_subject' => 'My ticket',
        'details' => ['tag_name' => 'urgent'],
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/activity-feed', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1);
    expect($response->json('0.event_type'))->toBe('tag_added');
});

test('activity-feed: returns expected JSON shape', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    ActivityLog::create([
        'organization_id' => $this->org->id,
        'ticket_id' => $ticket->id,
        'ticket_number' => $ticket->ticket_number,
        'ticket_subject' => $ticket->subject,
        'event_type' => 'status_changed',
        'actor_name' => 'Jan de Vries',
        'details' => ['old_value' => 'Nieuw', 'new_value' => 'In behandeling'],
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/activity-feed', $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            '*' => [
                'id',
                'event_type',
                'actor_name',
                'actor_id',
                'ticket_id',
                'ticket_number',
                'ticket_subject',
                'details',
                'created_at',
            ],
        ]);

    $entry = $response->json('0');
    expect($entry['event_type'])->toBe('status_changed');
    expect($entry['actor_name'])->toBe('Jan de Vries');
    expect($entry['details'])->toBe(['old_value' => 'Nieuw', 'new_value' => 'In behandeling']);
    expect($entry['created_at'])->toBeString();
});

// === My Stats Endpoint ===

test('my-stats: unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/dashboard/my-stats', $this->headers)
        ->assertUnauthorized();
});

test('my-stats: missing org header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/my-stats')
        ->assertStatus(422);
});

test('my-stats: returns zeroes when agent has no assignments', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/my-stats', $this->headers);

    $response->assertOk()
        ->assertJson([
            'assigned_count' => 0,
            'resolved_count' => 0,
            'assigned_this_week' => 0,
            'resolved_this_week' => 0,
            'resolution_rate' => null,
            'avg_response_time_hours' => null,
        ]);

    $trend = $response->json('weekly_trend');
    expect($trend)->toHaveCount(7);
    foreach ($trend as $day) {
        expect($day)->toHaveKeys(['date', 'assigned', 'resolved']);
        expect($day['assigned'])->toBe(0);
        expect($day['resolved'])->toBe(0);
    }
});

test('my-stats: returns correct assigned and resolved counts', function () {
    $resolved = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'resolved',
        'created_at' => now()->subHours(3),
        'first_response_at' => now()->subHours(1),
        'resolved_at' => now(),
    ]);
    $open = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'new',
    ]);

    TicketAssignee::create(['ticket_id' => $resolved->id, 'user_id' => $this->user->id, 'assigned_at' => now()->subHours(3)]);
    TicketAssignee::create(['ticket_id' => $open->id, 'user_id' => $this->user->id, 'assigned_at' => now()]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/my-stats', $this->headers);

    $response->assertOk()
        ->assertJson([
            'assigned_count' => 2,
            'resolved_count' => 1,
            'assigned_this_week' => 2,
            'resolved_this_week' => 1,
        ]);

    expect($response->json('resolution_rate'))->toEqual(50.0);
    expect($response->json('avg_response_time_hours'))->toEqual(2.0);
});

test('my-stats: excludes tickets from other orgs', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    TicketAssignee::create(['ticket_id' => $otherTicket->id, 'user_id' => $this->user->id, 'assigned_at' => now()]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/my-stats', $this->headers);

    $response->assertOk()
        ->assertJson(['assigned_count' => 0, 'assigned_this_week' => 0]);
});

test('my-stats: excludes tickets assigned to other agents', function () {
    $otherAgent = User::factory()->create();

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $otherAgent->id, 'assigned_at' => now()]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/my-stats', $this->headers);

    $response->assertOk()
        ->assertJson(['assigned_count' => 0]);
});

test('my-stats: weekly_trend returns 7 entries with assigned and resolved per day', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'resolved',
        'resolved_at' => now(),
    ]);
    TicketAssignee::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->user->id,
        'assigned_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/my-stats', $this->headers);

    $response->assertOk();
    $trend = $response->json('weekly_trend');
    expect($trend)->toHaveCount(7);

    $today = now()->toDateString();
    $todayEntry = collect($trend)->firstWhere('date', $today);
    expect($todayEntry['assigned'])->toBe(1);
    expect($todayEntry['resolved'])->toBe(1);
});

test('my-stats: returns null avg_response_time_hours when no responses', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'first_response_at' => null,
    ]);
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $this->user->id, 'assigned_at' => now()]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/my-stats', $this->headers);

    $response->assertOk()
        ->assertJson(['avg_response_time_hours' => null]);
});

test('my-stats: week boundary — last week assignment excluded from weekly counts', function () {
    $lastWeek = now()->startOfWeek()->subDay();

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'resolved',
        'resolved_at' => $lastWeek,
    ]);
    TicketAssignee::forceCreate([
        'ticket_id' => $ticket->id,
        'user_id' => $this->user->id,
        'assigned_at' => $lastWeek,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/my-stats', $this->headers);

    $response->assertOk()
        ->assertJson([
            'assigned_count' => 1,
            'resolved_count' => 1,
            'assigned_this_week' => 0,
            'resolved_this_week' => 0,
        ]);

    $trend = $response->json('weekly_trend');
    foreach ($trend as $day) {
        expect($day['assigned'])->toBe(0);
        expect($day['resolved'])->toBe(0);
    }
});

// === Empty organization ===

test('all endpoints return empty/zero for org with no data', function () {
    $stats = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/stats', $this->headers);

    $stats->assertOk()
        ->assertJson([
            'new_count' => 0,
            'in_progress_count' => 0,
            'resolved_count' => 0,
            'closed_count' => 0,
            'avg_response_time_hours' => null,
            'avg_resolution_time_hours' => null,
            'this_week_count' => 0,
            'sla_breached_count' => 0,
            'sla_breaching_soon_count' => 0,
            'sla_compliance_rate' => null,
            'sla_projected_compliance_rate' => null,
        ]);

    $trend = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/trend', $this->headers);

    $trend->assertOk()->assertJsonCount(14);
    foreach ($trend->json() as $day) {
        expect($day['created'])->toBe(0);
        expect($day['resolved'])->toBe(0);
    }

    $agents = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/agent-stats', $this->headers);
    $agents->assertOk()->assertExactJson([]);

    $feed = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/activity-feed', $this->headers);
    $feed->assertOk()->assertExactJson([]);

    $myStats = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/my-stats', $this->headers);
    $myStats->assertOk()
        ->assertJson([
            'assigned_count' => 0,
            'resolved_count' => 0,
            'assigned_this_week' => 0,
            'resolved_this_week' => 0,
            'resolution_rate' => null,
            'avg_response_time_hours' => null,
        ]);
    expect($myStats->json('weekly_trend'))->toHaveCount(7);
});
