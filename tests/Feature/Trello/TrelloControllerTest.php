<?php

use App\Enums\AppRole;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketTrelloConnection;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config(['services.trello.key' => 'test-trello-api-key']);

    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create([
        'trello_api_token' => 'test-trello-token',
    ]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->for($this->org)->create();
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Auth ---

it('returns 401 for unauthenticated board request', function (): void {
    $this->getJson('/api/v1/trello/boards', $this->headers)
        ->assertUnauthorized();
});

// --- OAuth URL ---

it('returns 401 when unauthenticated for oauth url', function (): void {
    $this->getJson('/api/v1/trello/oauth-url', $this->headers)
        ->assertUnauthorized();
});

it('returns trello oauth url when key is configured', function (): void {
    $this->actingAs($this->user)
        ->getJson('/api/v1/trello/oauth-url', $this->headers)
        ->assertOk()
        ->assertJsonStructure(['url'])
        ->assertJsonPath('url', fn ($url) => str_contains($url, 'trello.com/1/authorize')
            && str_contains($url, 'key=test-trello-api-key'));
});

it('returns 422 when trello key is not configured for oauth url', function (): void {
    config(['services.trello.key' => null]);

    $this->actingAs($this->user)
        ->getJson('/api/v1/trello/oauth-url', $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Trello API-sleutel niet geconfigureerd.');
});

// --- Boards ---

it('returns boards from Trello API', function (): void {
    Http::fake([
        'api.trello.com/1/members/me/boards*' => Http::response([
            ['id' => 'board-1', 'name' => 'My Board', 'url' => 'https://trello.com/b/board-1'],
        ]),
    ]);

    $this->actingAs($this->user)
        ->getJson('/api/v1/trello/boards', $this->headers)
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', 'board-1')
        ->assertJsonPath('0.name', 'My Board');
});

it('returns 422 when org has no trello token', function (): void {
    $this->org->update(['trello_api_token' => null]);

    $this->actingAs($this->user)
        ->getJson('/api/v1/trello/boards', $this->headers)
        ->assertStatus(422);
});

// --- Board Lists ---

it('returns lists for a board', function (): void {
    Http::fake([
        'api.trello.com/1/boards/board-1/lists*' => Http::response([
            ['id' => 'list-1', 'name' => 'To Do'],
            ['id' => 'list-2', 'name' => 'Done'],
        ]),
    ]);

    $this->actingAs($this->user)
        ->getJson('/api/v1/trello/boards/board-1/lists', $this->headers)
        ->assertOk()
        ->assertJsonCount(2)
        ->assertJsonPath('0.name', 'To Do');
});

// --- Create Card ---

it('creates a Trello card', function (): void {
    Http::fake([
        'api.trello.com/1/cards' => Http::response([
            'id' => 'card-123',
            'url' => 'https://trello.com/c/card-123',
        ]),
    ]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/trello/cards', [
            'list_id' => 'list-1',
            'name' => 'Test Card',
            'description' => 'Card description',
        ], $this->headers)
        ->assertStatus(201)
        ->assertJsonPath('id', 'card-123')
        ->assertJsonPath('url', 'https://trello.com/c/card-123');
});

it('validates card creation payload', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/v1/trello/cards', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['list_id', 'name']);
});

// --- Ticket Trello Connection ---

it('returns ticket trello connection', function (): void {
    $connection = TicketTrelloConnection::factory()->create([
        'ticket_id' => $this->ticket->id,
        'board_id' => 'board-1',
        'board_name' => 'My Board',
        'board_url' => 'https://trello.com/b/board-1',
        'card_id' => 'card-1',
        'card_url' => 'https://trello.com/c/card-1',
        'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/trello", $this->headers)
        ->assertOk()
        ->assertJsonPath('id', $connection->id)
        ->assertJsonPath('board_id', 'board-1')
        ->assertJsonPath('card_id', 'card-1')
        ->assertJsonPath('card_url', 'https://trello.com/c/card-1');
});

it('returns 404 when ticket has no trello connection', function (): void {
    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/trello", $this->headers)
        ->assertNotFound();
});

it('creates a ticket trello connection', function (): void {
    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/trello", [
            'board_id' => 'board-1',
            'board_name' => 'My Board',
            'board_url' => 'https://trello.com/b/board-1',
            'card_id' => 'card-1',
            'card_url' => 'https://trello.com/c/card-1',
        ], $this->headers)
        ->assertStatus(201)
        ->assertJsonPath('ticket_id', $this->ticket->id)
        ->assertJsonPath('board_id', 'board-1')
        ->assertJsonPath('card_id', 'card-1');

    $this->assertDatabaseHas('ticket_trello_connections', [
        'ticket_id' => $this->ticket->id,
        'board_id' => 'board-1',
    ]);
});

it('validates connection creation payload', function (): void {
    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/trello", [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['board_id', 'board_name']);
});

it('deletes a ticket trello connection', function (): void {
    TicketTrelloConnection::factory()->create([
        'ticket_id' => $this->ticket->id,
        'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tickets/{$this->ticket->id}/trello", [], $this->headers)
        ->assertNoContent();

    $this->assertDatabaseMissing('ticket_trello_connections', [
        'ticket_id' => $this->ticket->id,
    ]);
});

it('returns 404 for connection on cross-org ticket', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->for($otherOrg)->create();
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$otherTicket->id}/trello", $this->headers)
        ->assertNotFound();
});

// --- Trello API failure ---

it('returns 422 when Trello API fails on boards', function (): void {
    Http::fake([
        'api.trello.com/1/members/me/boards*' => Http::response('Unauthorized', 401),
    ]);

    $this->actingAs($this->user)
        ->getJson('/api/v1/trello/boards', $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Trello boards konden niet worden opgehaald.');
});

it('returns 422 with clear message when Trello API key is missing', function (): void {
    config(['services.trello.key' => null]);

    $this->actingAs($this->user)
        ->getJson('/api/v1/trello/boards', $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Trello API-sleutel niet geconfigureerd.');
});

// --- Upsert on re-link ---

it('upserts connection on re-link without 409', function (): void {
    TicketTrelloConnection::factory()->create([
        'ticket_id' => $this->ticket->id,
        'board_id' => 'old-board',
        'board_name' => 'Old Board',
        'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/trello", [
            'board_id' => 'new-board',
            'board_name' => 'New Board',
            'board_url' => 'https://trello.com/b/new-board',
        ], $this->headers)
        ->assertStatus(201)
        ->assertJsonPath('board_id', 'new-board')
        ->assertJsonPath('board_name', 'New Board');

    $this->assertDatabaseCount('ticket_trello_connections', 1);
    $this->assertDatabaseHas('ticket_trello_connections', [
        'ticket_id' => $this->ticket->id,
        'board_id' => 'new-board',
    ]);
});
