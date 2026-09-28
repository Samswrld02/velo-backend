<?php

use App\Enums\AppRole;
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

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Auth & Middleware ---

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/crm/pipelines', $this->headers)
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/crm/pipelines')
        ->assertStatus(422);
});

test('non-member organization returns 403', function () {
    $otherOrg = Organization::factory()->create();

    $this->actingAs($this->user)
        ->getJson('/api/v1/crm/pipelines', ['X-Organization-Id' => $otherOrg->id])
        ->assertForbidden();
});

// --- Index ---

test('index returns only current org pipelines', function () {
    CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    CrmPipeline::factory()->create(); // other org

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/pipelines', $this->headers);

    $response->assertOk()
        ->assertJsonCount(2);
});

test('index returns pipelines with stages ordered by order_index', function () {
    $pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    CrmPipelineStage::factory()->create(['pipeline_id' => $pipeline->id, 'order_index' => 2, 'name' => 'Second']);
    CrmPipelineStage::factory()->create(['pipeline_id' => $pipeline->id, 'order_index' => 0, 'name' => 'First']);
    CrmPipelineStage::factory()->create(['pipeline_id' => $pipeline->id, 'order_index' => 1, 'name' => 'Middle']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/pipelines', $this->headers);

    $response->assertOk();
    $stages = $response->json('0.stages');
    expect($stages[0]['name'])->toBe('First');
    expect($stages[1]['name'])->toBe('Middle');
    expect($stages[2]['name'])->toBe('Second');
});

// --- Store ---

test('store creates pipeline with 6 default stages', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/crm/pipelines', [
            'name' => 'Sales Pipeline',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('name', 'Sales Pipeline')
        ->assertJsonPath('organization_id', $this->org->id)
        ->assertJsonCount(6, 'stages');

    $stages = $response->json('stages');
    expect($stages[0]['name'])->toBe('Lead');
    expect($stages[4]['name'])->toBe('Gewonnen');
    expect($stages[4]['is_won'])->toBeTrue();
    expect($stages[5]['name'])->toBe('Verloren');
    expect($stages[5]['is_lost'])->toBeTrue();
});

test('store with is_default clears other default pipelines', function () {
    $existing = CrmPipeline::factory()->default()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/crm/pipelines', [
            'name' => 'New Default',
            'is_default' => true,
        ], $this->headers)
        ->assertCreated()
        ->assertJsonPath('is_default', true);

    expect($existing->fresh()->is_default)->toBeFalse();
});

test('store validates required name', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/crm/pipelines', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

// --- Show ---

test('show returns pipeline with stages', function () {
    $pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    CrmPipelineStage::factory()->create(['pipeline_id' => $pipeline->id, 'order_index' => 0]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/crm/pipelines/{$pipeline->id}", $this->headers);

    $response->assertOk()
        ->assertJsonPath('id', $pipeline->id)
        ->assertJsonStructure(['id', 'name', 'organization_id', 'is_default', 'stages', 'created_at', 'updated_at']);
});

test('show returns 404 for cross-org pipeline', function () {
    $otherPipeline = CrmPipeline::factory()->create();

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/pipelines/{$otherPipeline->id}", $this->headers)
        ->assertNotFound();
});

// --- Update ---

test('update modifies pipeline fields', function () {
    $pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id, 'name' => 'Old Name']);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/crm/pipelines/{$pipeline->id}", [
            'name' => 'New Name',
            'description' => 'Updated description',
        ], $this->headers)
        ->assertOk()
        ->assertJsonPath('name', 'New Name')
        ->assertJsonPath('description', 'Updated description');
});

test('update with is_default clears other defaults', function () {
    $default = CrmPipeline::factory()->default()->create(['organization_id' => $this->org->id]);
    $other = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/crm/pipelines/{$other->id}", [
            'is_default' => true,
        ], $this->headers)
        ->assertOk();

    expect($default->fresh()->is_default)->toBeFalse();
    expect($other->fresh()->is_default)->toBeTrue();
});

// --- Destroy ---

test('destroy deletes pipeline and stages', function () {
    $pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    CrmPipelineStage::factory()->create(['pipeline_id' => $pipeline->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/crm/pipelines/{$pipeline->id}", [], $this->headers)
        ->assertNoContent();

    expect(CrmPipeline::find($pipeline->id))->toBeNull();
    expect(CrmPipelineStage::where('pipeline_id', $pipeline->id)->count())->toBe(0);
});

test('destroy returns 422 when pipeline has deals', function () {
    $pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    $stage = CrmPipelineStage::factory()->create(['pipeline_id' => $pipeline->id]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $pipeline->id,
        'stage_id' => $stage->id,
    ]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/crm/pipelines/{$pipeline->id}", [], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Pipeline heeft actieve deals en kan niet worden verwijderd.');
});
