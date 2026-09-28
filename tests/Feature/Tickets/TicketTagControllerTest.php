<?php

use App\Enums\AppRole;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\TicketTag;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);
});

test('index returns org-scoped tags ordered by name', function () {
    TicketTag::create(['organization_id' => $this->org->id, 'name' => 'Zzz', 'color' => '#ff0000']);
    TicketTag::create(['organization_id' => $this->org->id, 'name' => 'Aaa', 'color' => '#00ff00']);

    // Tag from another org — should not appear
    $otherOrg = Organization::factory()->create();
    TicketTag::create(['organization_id' => $otherOrg->id, 'name' => 'Other', 'color' => '#0000ff']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tags', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(2)
        ->assertJsonPath('0.name', 'Aaa')
        ->assertJsonPath('1.name', 'Zzz');
});

test('store creates tag and returns 201', function () {
    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tags', [
            'name' => 'billing',
            'color' => '#ff5733',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonStructure(['id', 'name', 'color', 'organization_id', 'created_at'])
        ->assertJsonPath('name', 'billing')
        ->assertJsonPath('color', '#ff5733')
        ->assertJsonPath('organization_id', $this->org->id);
});

test('store duplicate name returns 422', function () {
    TicketTag::create(['organization_id' => $this->org->id, 'name' => 'billing', 'color' => '#ff0000']);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tags', [
            'name' => 'billing',
            'color' => '#00ff00',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertStatus(422)
        ->assertJsonPath('message', 'Er bestaat al een tag met deze naam.');
});

test('show returns tag', function () {
    $tag = TicketTag::create(['organization_id' => $this->org->id, 'name' => 'urgent', 'color' => '#ff0000']);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tags/{$tag->id}", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('id', $tag->id)
        ->assertJsonPath('name', 'urgent');
});

test('update changes tag name and color', function () {
    $tag = TicketTag::create(['organization_id' => $this->org->id, 'name' => 'old', 'color' => '#ff0000']);

    $response = $this->actingAs($this->admin)
        ->patchJson("/api/v1/tags/{$tag->id}", [
            'name' => 'new',
            'color' => '#00ff00',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('name', 'new')
        ->assertJsonPath('color', '#00ff00');
});

test('update duplicate name returns 422', function () {
    TicketTag::create(['organization_id' => $this->org->id, 'name' => 'existing', 'color' => '#ff0000']);
    $tag = TicketTag::create(['organization_id' => $this->org->id, 'name' => 'other', 'color' => '#00ff00']);

    $response = $this->actingAs($this->admin)
        ->patchJson("/api/v1/tags/{$tag->id}", [
            'name' => 'existing',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertStatus(422);
});

test('destroy deletes tag and returns 204', function () {
    $tag = TicketTag::create(['organization_id' => $this->org->id, 'name' => 'delete-me', 'color' => '#ff0000']);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/tags/{$tag->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    expect(TicketTag::find($tag->id))->toBeNull();
});

test('tag from another org returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $tag = TicketTag::create(['organization_id' => $otherOrg->id, 'name' => 'other', 'color' => '#ff0000']);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tags/{$tag->id}", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tags/{$tag->id}", ['name' => 'hacked'], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tags/{$tag->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/tags', ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});
