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
use App\Services\ClaudeCodeService;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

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

test('returns suggestions from claude code', function () {
    $suggestions = [
        ['label' => 'Bevestiging', 'body' => 'Bedankt voor uw bericht. We gaan hiermee aan de slag.'],
        ['label' => 'Meer info nodig', 'body' => 'Kunt u meer details geven over het probleem?'],
    ];

    $this->mock(ClaudeCodeService::class, function ($mock) use ($suggestions) {
        $mock->shouldReceive('ask')
            ->once()
            ->andReturn(json_encode(['result' => json_encode($suggestions)]));
    });

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(2, 'suggestions')
        ->assertJsonPath('suggestions.0.label', 'Bevestiging')
        ->assertJsonPath('suggestions.1.label', 'Meer info nodig');
});

test('includes ticket messages in prompt', function () {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'visibility' => MessageVisibility::Public,
        'body' => '<p>Mijn fiets is kapot</p>',
    ]);

    $this->mock(ClaudeCodeService::class, function ($mock) {
        $mock->shouldReceive('ask')
            ->once()
            ->withArgs(function (string $prompt) {
                return str_contains($prompt, 'Mijn fiets is kapot')
                    && str_contains($prompt, 'Fiets reparatie nodig');
            })
            ->andReturn(json_encode(['result' => '[]']));
    });

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();
});

test('returns empty suggestions when ssh config is missing', function () {
    $this->mock(ClaudeCodeService::class, function ($mock) {
        $mock->shouldReceive('ask')
            ->once()
            ->andThrow(new RuntimeException('Claude Code SSH-configuratie is niet volledig.'));
    });

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('suggestions', [])
        ->assertJsonMissing(['error']);
});

test('returns empty suggestions on claude code failure', function () {
    $this->mock(ClaudeCodeService::class, function ($mock) {
        $mock->shouldReceive('ask')
            ->once()
            ->andThrow(new RuntimeException('AI-suggesties konden niet worden opgehaald.'));
    });

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('suggestions', [])
        ->assertJsonMissing(['error']);
});

test('handles malformed response gracefully', function () {
    $this->mock(ClaudeCodeService::class, function ($mock) {
        $mock->shouldReceive('ask')
            ->once()
            ->andReturn('not valid json');
    });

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

    $this->mock(ClaudeCodeService::class, function ($mock) {
        $mock->shouldReceive('ask')
            ->once()
            ->andReturn(json_encode(['result' => '[]']));
    });

    $this->actingAs($admin)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();
});

test('returns empty suggestions on claude code timeout', function () {
    $this->mock(ClaudeCodeService::class, function ($mock) {
        $mock->shouldReceive('ask')
            ->once()
            ->andThrow(new ProcessTimedOutException(
                new Process(['ssh']),
                ProcessTimedOutException::TYPE_GENERAL,
            ));
    });

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('suggestions', []);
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
        'author_type' => MessageAuthorType::Agent,
        'author_id' => $this->user->id,
        'visibility' => MessageVisibility::Internal,
        'body' => '<p>Interne notitie: klant is VIP</p>',
    ]);

    $this->mock(ClaudeCodeService::class, function ($mock) {
        $mock->shouldReceive('ask')
            ->once()
            ->withArgs(function (string $prompt) {
                return str_contains($prompt, 'Mijn fiets is kapot')
                    && ! str_contains($prompt, 'Interne notitie: klant is VIP');
            })
            ->andReturn(json_encode(['result' => '[]']));
    });

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/suggest-replies", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();
});
