<?php

use App\Enums\AppRole;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\TrelloEmailCommand;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Auth & Authorization ---

it('returns 401 for unauthenticated request', function (): void {
    $this->getJson('/api/v1/admin/trello-commands', $this->headers)
        ->assertUnauthorized();
});

it('returns 403 for non-admin user', function (): void {
    $this->actingAs($this->user)
        ->getJson('/api/v1/admin/trello-commands', $this->headers)
        ->assertForbidden();
});

// --- Index ---

it('returns trello commands for admin', function (): void {
    TrelloEmailCommand::factory()->count(2)->create([
        'contact_id' => $this->contact->id,
        'created_by' => $this->admin->id,
    ]);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/trello-commands', $this->headers)
        ->assertOk()
        ->assertJsonCount(2);
});

it('filters commands by contact_id', function (): void {
    $otherContact = Contact::factory()->create(['organization_id' => $this->org->id]);

    TrelloEmailCommand::factory()->create([
        'contact_id' => $this->contact->id,
        'created_by' => $this->admin->id,
    ]);
    TrelloEmailCommand::factory()->create([
        'contact_id' => $otherContact->id,
        'created_by' => $this->admin->id,
    ]);

    $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/trello-commands?filter[contact_id]={$this->contact->id}", $this->headers)
        ->assertOk()
        ->assertJsonCount(1);
});

it('does not return commands from other organizations', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    TrelloEmailCommand::factory()->create([
        'contact_id' => $this->contact->id,
        'created_by' => $this->admin->id,
    ]);
    TrelloEmailCommand::factory()->create([
        'contact_id' => $otherContact->id,
        'created_by' => $this->admin->id,
    ]);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/trello-commands', $this->headers)
        ->assertOk()
        ->assertJsonCount(1);
});

// --- Show ---

it('returns single trello command', function (): void {
    $command = TrelloEmailCommand::factory()->create([
        'contact_id' => $this->contact->id,
        'created_by' => $this->admin->id,
        'trigger_pattern' => 'urgent',
        'action_type' => 'create_card',
    ]);

    $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/trello-commands/{$command->id}", $this->headers)
        ->assertOk()
        ->assertJsonPath('id', $command->id)
        ->assertJsonPath('trigger_pattern', 'urgent')
        ->assertJsonPath('action_type', 'create_card');
});

it('returns 404 for command in another organization', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherCommand = TrelloEmailCommand::factory()->create([
        'contact_id' => $otherContact->id,
        'created_by' => $this->admin->id,
    ]);

    $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/trello-commands/{$otherCommand->id}", $this->headers)
        ->assertNotFound();
});

// --- Store ---

it('creates a trello command', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/trello-commands', [
            'contact_id' => $this->contact->id,
            'trigger_pattern' => 'urgent',
            'action_type' => 'create_card',
            'trello_list_id' => 'list-1',
            'trello_list_name' => 'To Do',
            'card_title_template' => '{subject}',
            'card_description_template' => 'Ticket #{ticket_number}',
            'is_active' => true,
        ], $this->headers)
        ->assertStatus(201)
        ->assertJsonPath('trigger_pattern', 'urgent')
        ->assertJsonPath('contact_id', $this->contact->id)
        ->assertJsonPath('created_by', $this->admin->id);

    $this->assertDatabaseHas('trello_email_commands', [
        'contact_id' => $this->contact->id,
        'trigger_pattern' => 'urgent',
    ]);
});

it('rejects command creation with cross-org contact', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/trello-commands', [
            'contact_id' => $otherContact->id,
            'trigger_pattern' => 'urgent',
            'action_type' => 'create_card',
            'trello_list_id' => 'list-1',
            'trello_list_name' => 'To Do',
        ], $this->headers)
        ->assertStatus(422);
});

it('validates required fields on store', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/trello-commands', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['contact_id', 'trigger_pattern', 'action_type', 'trello_list_id', 'trello_list_name']);
});

// --- Update ---

it('updates a trello command', function (): void {
    $command = TrelloEmailCommand::factory()->create([
        'contact_id' => $this->contact->id,
        'created_by' => $this->admin->id,
        'trigger_pattern' => 'old-pattern',
    ]);

    $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/trello-commands/{$command->id}", [
            'trigger_pattern' => 'new-pattern',
            'is_active' => false,
        ], $this->headers)
        ->assertOk()
        ->assertJsonPath('trigger_pattern', 'new-pattern')
        ->assertJsonPath('is_active', false);
});

// --- Destroy ---

it('deletes a trello command', function (): void {
    $command = TrelloEmailCommand::factory()->create([
        'contact_id' => $this->contact->id,
        'created_by' => $this->admin->id,
    ]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/trello-commands/{$command->id}", [], $this->headers)
        ->assertNoContent();

    expect(TrelloEmailCommand::find($command->id))->toBeNull();
});
