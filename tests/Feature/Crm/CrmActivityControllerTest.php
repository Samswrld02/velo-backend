<?php

use App\Enums\AppRole;
use App\Models\Contact;
use App\Models\CrmActivity;
use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    $this->stage = CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id, 'order_index' => 0]);
    $this->deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
    ]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Auth & Middleware ---

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/crm/activities', $this->headers)
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/crm/activities')
        ->assertStatus(422);
});

// --- Index ---

test('index returns paginated activities for current org', function () {
    CrmActivity::factory()->count(3)->create([
        'organization_id' => $this->org->id,
    ]);
    CrmActivity::factory()->create(); // other org

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/activities', $this->headers);

    $response->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonStructure([
            'data' => [['id', 'title', 'activity_type', 'is_completed', 'is_overdue', 'due_date', 'created_at']],
            'links',
            'meta',
        ]);
});

test('index filters by deal_id', function () {
    CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'deal_id' => $this->deal->id,
    ]);
    CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'deal_id' => null,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/crm/activities?filter[deal_id]={$this->deal->id}", $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.deal_id', $this->deal->id);
});

test('index filters by contact_id', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $contact->id,
    ]);
    CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => null,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/crm/activities?filter[contact_id]={$contact->id}", $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.contact_id', $contact->id);
});

test('index filters by type', function () {
    CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'activity_type' => 'call',
    ]);
    CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'activity_type' => 'meeting',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/activities?filter[type]=call', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.activity_type', 'call');
});

test('index filters by is_completed true', function () {
    CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'is_completed' => true,
        'completed_at' => now(),
    ]);
    CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'is_completed' => false,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/activities?filter[is_completed]=1', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_completed', true);
});

test('index filters by is_completed false', function () {
    CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'is_completed' => true,
        'completed_at' => now(),
    ]);
    CrmActivity::factory()->count(2)->create([
        'organization_id' => $this->org->id,
        'is_completed' => false,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/activities?filter[is_completed]=0', $this->headers);

    $response->assertOk()
        ->assertJsonCount(2, 'data');
});

test('index sorts activities with null due_date last by default', function () {
    $early = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'due_date' => now()->addDay(),
        'title' => 'Early',
    ]);
    $noDue = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'due_date' => null,
        'title' => 'No Due',
    ]);
    $late = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'due_date' => now()->addWeek(),
        'title' => 'Late',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/activities', $this->headers);

    $response->assertOk();
    $titles = collect($response->json('data'))->pluck('title')->all();
    expect($titles)->toBe(['Early', 'Late', 'No Due']);
});

// --- Store ---

test('store creates activity with correct fields', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/crm/activities', [
            'activity_type' => 'task',
            'title' => 'Follow up with client',
            'deal_id' => $this->deal->id,
            'contact_id' => $contact->id,
            'assigned_to' => $this->user->id,
            'description' => 'Call them tomorrow',
            'priority' => 'high',
            'due_date' => now()->addDays(3)->toDateString(),
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('title', 'Follow up with client')
        ->assertJsonPath('activity_type', 'task')
        ->assertJsonPath('priority', 'high')
        ->assertJsonPath('organization_id', $this->org->id)
        ->assertJsonPath('created_by', $this->user->id)
        ->assertJsonPath('is_completed', false)
        ->assertJsonPath('is_overdue', false);
});

test('store auto-sets completed_at when is_completed is true', function () {
    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/crm/activities', [
            'activity_type' => 'call',
            'title' => 'Quick call',
            'is_completed' => true,
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('is_completed', true);

    expect($response->json('completed_at'))->not->toBeNull();
});

test('store validates required fields', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/crm/activities', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['activity_type', 'title']);
});

test('store validates activity_type enum', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/crm/activities', [
            'activity_type' => 'invalid_type',
            'title' => 'Test',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('activity_type');
});

test('store validates deal_id belongs to current org', function () {
    $otherDeal = CrmDeal::factory()->create();

    $this->actingAs($this->user)
        ->postJson('/api/v1/crm/activities', [
            'activity_type' => 'task',
            'title' => 'Cross org task',
            'deal_id' => $otherDeal->id,
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('deal_id');
});

// --- Show ---

test('show returns activity with relations', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'deal_id' => $this->deal->id,
        'contact_id' => $contact->id,
        'assigned_to' => $this->user->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/crm/activities/{$activity->id}", $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            'id', 'title', 'activity_type', 'is_completed', 'is_overdue',
            'deal' => ['id', 'title'],
            'contact' => ['id', 'name', 'email'],
            'assignee' => ['id', 'name'],
        ]);
});

test('show returns 404 for cross-org activity', function () {
    $activity = CrmActivity::factory()->create();

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/activities/{$activity->id}", $this->headers)
        ->assertNotFound();
});

// --- Update ---

test('update modifies activity fields', function () {
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->user->id,
        'title' => 'Old Title',
        'priority' => 'normal',
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/crm/activities/{$activity->id}", [
            'title' => 'Updated Title',
            'priority' => 'high',
            'description' => 'Updated description',
        ], $this->headers)
        ->assertOk()
        ->assertJsonPath('title', 'Updated Title')
        ->assertJsonPath('priority', 'high')
        ->assertJsonPath('description', 'Updated description');
});

test('update auto-sets completed_at when toggling is_completed to true', function () {
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->user->id,
        'is_completed' => false,
        'completed_at' => null,
    ]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/crm/activities/{$activity->id}", [
            'is_completed' => true,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('is_completed', true);

    expect($response->json('completed_at'))->not->toBeNull();
});

test('update clears completed_at when toggling is_completed to false', function () {
    $activity = CrmActivity::factory()->completed()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->user->id,
    ]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/crm/activities/{$activity->id}", [
            'is_completed' => false,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('is_completed', false)
        ->assertJsonPath('completed_at', null);
});

test('update returns 404 for cross-org activity', function () {
    $activity = CrmActivity::factory()->create();

    $this->actingAs($this->user)
        ->patchJson("/api/v1/crm/activities/{$activity->id}", [
            'title' => 'Hacked',
        ], $this->headers)
        ->assertNotFound();
});

// --- Destroy ---

test('destroy deletes activity', function () {
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/crm/activities/{$activity->id}", [], $this->headers)
        ->assertNoContent();

    expect(CrmActivity::find($activity->id))->toBeNull();
});

test('destroy returns 404 for cross-org activity', function () {
    $activity = CrmActivity::factory()->create();

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/crm/activities/{$activity->id}", [], $this->headers)
        ->assertNotFound();
});

// --- is_overdue computation ---

test('is_overdue is true when past due and not completed', function () {
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'due_date' => now()->subDay(),
        'is_completed' => false,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/activities/{$activity->id}", $this->headers)
        ->assertOk()
        ->assertJsonPath('is_overdue', true);
});

test('is_overdue is false when future due and not completed', function () {
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'due_date' => now()->addDay(),
        'is_completed' => false,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/activities/{$activity->id}", $this->headers)
        ->assertOk()
        ->assertJsonPath('is_overdue', false);
});

test('is_overdue is false when past due but completed', function () {
    $activity = CrmActivity::factory()->completed()->create([
        'organization_id' => $this->org->id,
        'due_date' => now()->subDay(),
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/activities/{$activity->id}", $this->headers)
        ->assertOk()
        ->assertJsonPath('is_overdue', false);
});

test('is_overdue is false when no due_date set', function () {
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'due_date' => null,
        'is_completed' => false,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/activities/{$activity->id}", $this->headers)
        ->assertOk()
        ->assertJsonPath('is_overdue', false);
});
