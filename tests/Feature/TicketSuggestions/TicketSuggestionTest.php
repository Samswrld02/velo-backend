<?php

use App\Enums\AppRole;
use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Fiets reparatie nodig',
    ]);
});

test('unauthenticated request returns 401', function () {
    $this->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

test('cross-org ticket access returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$otherTicket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('returns suggestions from anthropic api', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [
                [
                    'type' => 'text',
                    'text' => json_encode([
                        ['label' => 'Bevestiging', 'body' => 'Bedankt voor uw bericht. We gaan hiermee aan de slag.'],
                        ['label' => 'Meer info nodig', 'body' => 'Kunt u meer details geven over het probleem?'],
                    ]),
                ],
            ],
        ]),
    ]);

    config(['services.anthropic.api_key' => 'test-key']);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(2, 'suggestions')
        ->assertJsonPath('suggestions.0.label', 'Bevestiging')
        ->assertJsonPath('suggestions.1.label', 'Meer info nodig');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'api.anthropic.com/v1/messages')
            && $request->header('x-api-key')[0] === 'test-key';
    });
});

test('includes ticket messages in prompt', function () {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'visibility' => MessageVisibility::Public,
        'body' => '<p>Mijn fiets is kapot</p>',
    ]);

    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => '[]']],
        ]),
    ]);

    config(['services.anthropic.api_key' => 'test-key']);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    Http::assertSent(function ($request) {
        $body = $request->data();
        $userContent = $body['messages'][0]['content'] ?? '';

        return str_contains($userContent, 'Mijn fiets is kapot')
            && str_contains($userContent, 'Fiets reparatie nodig');
    });
});

test('returns empty suggestions when api key is not configured', function () {
    config(['services.anthropic.api_key' => '']);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('suggestions', [])
        ->assertJsonMissing(['error']);
});

test('returns empty suggestions on api failure', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(['error' => 'rate_limit'], 429),
    ]);

    config(['services.anthropic.api_key' => 'test-key']);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('suggestions', [])
        ->assertJsonMissing(['error']);
});

test('handles malformed api response gracefully', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'not valid json']],
        ]),
    ]);

    config(['services.anthropic.api_key' => 'test-key']);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('suggestions', []);
});

test('user without inbox access cannot get suggestions', function () {
    $otherUser = User::factory()->create();
    UserRole::create(['user_id' => $otherUser->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $otherUser->id]);

    $this->actingAs($otherUser)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

test('admin can access suggestions without inbox membership', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => '[]']],
        ]),
    ]);

    config(['services.anthropic.api_key' => 'test-key']);

    $this->actingAs($admin)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();
});

test('internal notes are excluded from prompt sent to ai', function () {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'visibility' => MessageVisibility::Public,
        'body' => '<p>Mijn fiets is kapot</p>',
    ]);

    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::User,
        'author_id' => $this->user->id,
        'visibility' => MessageVisibility::Internal,
        'body' => '<p>Interne notitie: klant is VIP</p>',
    ]);

    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => '[]']],
        ]),
    ]);

    config(['services.anthropic.api_key' => 'test-key']);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    Http::assertSent(function ($request) {
        $body = $request->data();
        $userContent = $body['messages'][0]['content'] ?? '';

        return str_contains($userContent, 'Mijn fiets is kapot')
            && ! str_contains($userContent, 'Interne notitie: klant is VIP');
    });
});
