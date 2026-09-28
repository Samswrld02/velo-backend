<?php

use App\Enums\AppRole;
use App\Models\Contact;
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

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Auth & Middleware ---

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/crm/deals', $this->headers)
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/crm/deals')
        ->assertStatus(422);
});

// --- Index ---

test('index returns paginated deals for current org', function () {
    CrmDeal::factory()->count(3)->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
    ]);
    CrmDeal::factory()->create(); // other org

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/deals', $this->headers);

    $response->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonStructure([
            'data' => [['id', 'title', 'value', 'currency', 'pipeline_id', 'stage_id', 'is_rotting', 'created_at']],
            'links',
            'meta',
        ]);
});

test('index filters by pipeline_id', function () {
    $otherPipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    $otherStage = CrmPipelineStage::factory()->create(['pipeline_id' => $otherPipeline->id]);

    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $otherPipeline->id,
        'stage_id' => $otherStage->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/crm/deals?filter[pipeline_id]={$this->pipeline->id}", $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.pipeline_id', $this->pipeline->id);
});

test('index filters by search on title', function () {
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
        'title' => 'Enterprise Contract',
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
        'title' => 'Small Deal',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/deals?filter[search]=Enterprise', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'Enterprise Contract');
});

// --- Store ---

test('store creates deal with stage_changed_at', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/crm/deals', [
            'pipeline_id' => $this->pipeline->id,
            'stage_id' => $this->stage->id,
            'contact_id' => $contact->id,
            'owner_id' => $this->user->id,
            'title' => 'New Deal',
            'value' => 5000.50,
            'probability' => 75,
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('title', 'New Deal')
        ->assertJsonPath('value', '5000.50')
        ->assertJsonPath('currency', 'EUR')
        ->assertJsonPath('organization_id', $this->org->id);

    expect($response->json('stage_changed_at'))->not->toBeNull();
});

test('store with stage from wrong pipeline returns 422', function () {
    $otherPipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    $otherStage = CrmPipelineStage::factory()->create(['pipeline_id' => $otherPipeline->id]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/crm/deals', [
            'pipeline_id' => $this->pipeline->id,
            'stage_id' => $otherStage->id,
            'title' => 'Bad Deal',
        ], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Stage behoort niet tot deze pipeline.');
});

test('store validates required fields', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/crm/deals', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['pipeline_id', 'stage_id', 'title']);
});

test('store validates pipeline belongs to current org', function () {
    $otherPipeline = CrmPipeline::factory()->create();
    $otherStage = CrmPipelineStage::factory()->create(['pipeline_id' => $otherPipeline->id]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/crm/deals', [
            'pipeline_id' => $otherPipeline->id,
            'stage_id' => $otherStage->id,
            'title' => 'Cross Org Deal',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('pipeline_id');
});

// --- Show ---

test('show returns deal with is_rotting false for new deal', function () {
    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
        'stage_changed_at' => now(),
        'rotting_days' => 14,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/crm/deals/{$deal->id}", $this->headers);

    $response->assertOk()
        ->assertJsonPath('is_rotting', false)
        ->assertJsonStructure(['id', 'title', 'value', 'is_rotting', 'stage', 'contact', 'owner']);
});

test('show returns deal with is_rotting true for old deal', function () {
    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/deals/{$deal->id}", $this->headers)
        ->assertOk()
        ->assertJsonPath('is_rotting', true);
});

test('show returns is_rotting false for won stage regardless of age', function () {
    $wonStage = CrmPipelineStage::factory()->won()->create(['pipeline_id' => $this->pipeline->id]);

    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $wonStage->id,
        'stage_changed_at' => now()->subDays(100),
        'rotting_days' => 14,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/deals/{$deal->id}", $this->headers)
        ->assertOk()
        ->assertJsonPath('is_rotting', false);
});

test('show returns 404 for cross-org deal', function () {
    $deal = CrmDeal::factory()->create();

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/deals/{$deal->id}", $this->headers)
        ->assertNotFound();
});

// --- Update ---

test('update modifies deal fields', function () {
    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
        'title' => 'Old Title',
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/crm/deals/{$deal->id}", [
            'title' => 'Updated Title',
            'value' => 10000,
            'notes' => 'Important deal',
        ], $this->headers)
        ->assertOk()
        ->assertJsonPath('title', 'Updated Title')
        ->assertJsonPath('notes', 'Important deal');
});

// --- Destroy ---

test('destroy deletes deal', function () {
    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'owner_id' => $this->user->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/crm/deals/{$deal->id}", [], $this->headers)
        ->assertNoContent();

    expect(CrmDeal::find($deal->id))->toBeNull();
});

// --- Move ---

test('move updates stage_id and resets stage_changed_at', function () {
    $newStage = CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id, 'order_index' => 1]);
    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
        'stage_changed_at' => now()->subDays(10),
    ]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/crm/deals/{$deal->id}/move", [
            'stage_id' => $newStage->id,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('stage_id', $newStage->id);

    $updatedDeal = $deal->fresh();
    expect($updatedDeal->stage_id)->toBe($newStage->id);
    expect($updatedDeal->stage_changed_at->diffInSeconds(now()))->toBeLessThan(5);
});

test('move with stage from different pipeline returns 422', function () {
    $otherPipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    $otherStage = CrmPipelineStage::factory()->create(['pipeline_id' => $otherPipeline->id]);

    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->stage->id,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/crm/deals/{$deal->id}/move", [
            'stage_id' => $otherStage->id,
        ], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Stage behoort niet tot deze pipeline.');
});

test('move returns 404 for cross-org deal', function () {
    $deal = CrmDeal::factory()->create();

    $this->actingAs($this->user)
        ->patchJson("/api/v1/crm/deals/{$deal->id}/move", [
            'stage_id' => $this->stage->id,
        ], $this->headers)
        ->assertNotFound();
});
