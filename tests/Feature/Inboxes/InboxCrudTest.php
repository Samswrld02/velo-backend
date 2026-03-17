<?php

use App\Enums\AppRole;
use App\Jobs\SyncGmailInboxJob;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Auth & Middleware ---

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/inboxes', $this->headers)
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/inboxes')
        ->assertStatus(422);
});

test('non-member organization returns 403', function () {
    $otherOrg = Organization::factory()->create();

    $this->actingAs($this->user)
        ->getJson('/api/v1/inboxes', ['X-Organization-Id' => $otherOrg->id])
        ->assertForbidden();
});

// --- Index ---

test('index returns paginated inboxes', function () {
    Inbox::factory()->count(3)->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/inboxes', $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [['id', 'name', 'email_address', 'connection_type', 'is_active', 'organization_id', 'created_at', 'updated_at']],
            'links',
            'meta',
        ])
        ->assertJsonCount(3, 'data');
});

test('gmail_credentials is not present in index response', function () {
    Inbox::factory()->gmail()->create([
        'organization_id' => $this->org->id,
        'gmail_credentials' => ['client_id' => 'test', 'client_secret' => 'secret'],
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/inboxes', $this->headers);

    $response->assertOk();
    $data = $response->json('data.0');
    expect($data)->not->toHaveKey('gmail_credentials');
    expect($data)->toHaveKey('gmail_connected');
});

test('index does not return inboxes from other organizations', function () {
    Inbox::factory()->create(['organization_id' => $this->org->id]);

    $otherOrg = Organization::factory()->create();
    Inbox::factory()->create(['organization_id' => $otherOrg->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/inboxes', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

test('index filters by is_active', function () {
    Inbox::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
    Inbox::factory()->inactive()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/inboxes?filter[is_active]=1', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_active', true);
});

test('index filters by connection_type', function () {
    Inbox::factory()->create(['organization_id' => $this->org->id, 'connection_type' => 'dns']);
    Inbox::factory()->gmail()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/inboxes?filter[connection_type]=gmail', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.connection_type', 'gmail');
});

test('index filters by search on name and email_address', function () {
    Inbox::factory()->create(['organization_id' => $this->org->id, 'name' => 'Support Inbox']);
    Inbox::factory()->create(['organization_id' => $this->org->id, 'name' => 'Sales Inbox']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/inboxes?filter[search]=Support', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Support Inbox');
});

test('index sorts by name by default', function () {
    Inbox::factory()->create(['organization_id' => $this->org->id, 'name' => 'Zebra Inbox']);
    Inbox::factory()->create(['organization_id' => $this->org->id, 'name' => 'Alpha Inbox']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/inboxes', $this->headers);

    $response->assertOk();
    $data = $response->json('data');
    expect($data[0]['name'])->toBe('Alpha Inbox');
    expect($data[1]['name'])->toBe('Zebra Inbox');
});

// --- Show ---

test('inbox member can view inbox with users', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $inbox->id, 'user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/inboxes/{$inbox->id}", $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            'id', 'name', 'email_address', 'connection_type', 'is_active',
            'organization_id', 'reply_from_email', 'gmail_connected',
            'discord_webhook_url', 'discord_log_webhook_url',
            'last_synced_at', 'users', 'created_at', 'updated_at',
        ]);
});

test('non-member non-admin cannot view inbox', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/inboxes/{$inbox->id}", $this->headers)
        ->assertForbidden();
});

test('admin can view any inbox', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->admin)
        ->getJson("/api/v1/inboxes/{$inbox->id}", $this->headers)
        ->assertOk();
});

test('show returns 404 for inbox in another organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);

    $this->actingAs($this->admin)
        ->getJson("/api/v1/inboxes/{$otherInbox->id}", $this->headers)
        ->assertNotFound();
});

// --- Store ---

test('admin can create inbox', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/inboxes', [
            'name' => 'New Inbox',
            'email_address' => 'new@example.com',
            'connection_type' => 'dns',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('name', 'New Inbox')
        ->assertJsonPath('email_address', 'new@example.com')
        ->assertJsonPath('connection_type', 'dns')
        ->assertJsonPath('organization_id', $this->org->id);

    $this->assertDatabaseHas('inboxes', [
        'email_address' => 'new@example.com',
        'organization_id' => $this->org->id,
    ]);
});

test('non-admin cannot create inbox', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/inboxes', [
            'name' => 'New Inbox',
            'email_address' => 'new@example.com',
            'connection_type' => 'dns',
        ], $this->headers)
        ->assertForbidden();
});

test('store validates required fields', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/inboxes', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'email_address', 'connection_type']);
});

test('store enforces unique email_address', function () {
    Inbox::factory()->create(['email_address' => 'taken@example.com']);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/inboxes', [
            'name' => 'Duplicate',
            'email_address' => 'taken@example.com',
            'connection_type' => 'dns',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email_address']);
});

test('store validates connection_type values', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/inboxes', [
            'name' => 'Bad Type',
            'email_address' => 'bad@example.com',
            'connection_type' => 'invalid',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['connection_type']);
});

// --- Update ---

test('admin can update inbox', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$inbox->id}", [
            'name' => 'Updated Inbox',
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('name', 'Updated Inbox');
});

test('non-admin cannot update inbox', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/inboxes/{$inbox->id}", [
            'name' => 'Should Fail',
        ], $this->headers)
        ->assertForbidden();
});

test('update ignores own email_address on unique check', function () {
    $inbox = Inbox::factory()->create([
        'organization_id' => $this->org->id,
        'email_address' => 'self@example.com',
    ]);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$inbox->id}", [
            'email_address' => 'self@example.com',
        ], $this->headers)
        ->assertOk();
});

test('update returns 404 for inbox in another organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$otherInbox->id}", [
            'name' => 'Should Fail',
        ], $this->headers)
        ->assertNotFound();
});

// --- Destroy ---

test('admin can delete inbox', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/inboxes/{$inbox->id}", [], $this->headers)
        ->assertNoContent();

    expect(Inbox::find($inbox->id))->toBeNull();
});

test('non-admin cannot delete inbox', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/inboxes/{$inbox->id}", [], $this->headers)
        ->assertForbidden();
});

// --- syncGmail ---

test('admin can trigger gmail sync on gmail inbox', function () {
    Queue::fake();

    $inbox = Inbox::factory()->gmail()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/inboxes/{$inbox->id}/sync-gmail", [], $this->headers);

    $response->assertStatus(202)
        ->assertJsonPath('message', 'Synchronisatie gestart.');

    Queue::assertPushedOn('gmail', SyncGmailInboxJob::class, function (SyncGmailInboxJob $job) use ($inbox) {
        return $job->inboxId === $inbox->id;
    });
});

test('syncGmail returns 422 for dns inbox', function () {
    $inbox = Inbox::factory()->create([
        'organization_id' => $this->org->id,
        'connection_type' => 'dns',
    ]);

    $this->actingAs($this->admin)
        ->postJson("/api/v1/inboxes/{$inbox->id}/sync-gmail", [], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Dit postvak is niet van het type Gmail.');
});

test('non-admin cannot trigger gmail sync', function () {
    $inbox = Inbox::factory()->gmail()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/inboxes/{$inbox->id}/sync-gmail", [], $this->headers)
        ->assertForbidden();
});
