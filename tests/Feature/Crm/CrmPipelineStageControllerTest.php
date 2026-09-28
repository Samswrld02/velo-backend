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

    $this->pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Index ---

test('index returns stages ordered by order_index', function () {
    CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id, 'order_index' => 2, 'name' => 'C']);
    CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id, 'order_index' => 0, 'name' => 'A']);
    CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id, 'order_index' => 1, 'name' => 'B']);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/crm/pipelines/{$this->pipeline->id}/stages", $this->headers);

    $response->assertOk()->assertJsonCount(3);
    expect($response->json('0.name'))->toBe('A');
    expect($response->json('1.name'))->toBe('B');
    expect($response->json('2.name'))->toBe('C');
});

test('index returns 404 for cross-org pipeline', function () {
    $otherPipeline = CrmPipeline::factory()->create();

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/pipelines/{$otherPipeline->id}/stages", $this->headers)
        ->assertNotFound();
});

// --- Store ---

test('store creates stage in pipeline', function () {
    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/crm/pipelines/{$this->pipeline->id}/stages", [
            'name' => 'New Stage',
            'color' => '#ff5733',
            'order_index' => 0,
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('name', 'New Stage')
        ->assertJsonPath('color', '#ff5733')
        ->assertJsonPath('pipeline_id', $this->pipeline->id);
});

test('store validates color hex format', function () {
    $this->actingAs($this->user)
        ->postJson("/api/v1/crm/pipelines/{$this->pipeline->id}/stages", [
            'name' => 'Test',
            'color' => 'invalid',
            'order_index' => 0,
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('color');
});

// --- Show ---

test('show returns stage', function () {
    $stage = CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/pipelines/{$this->pipeline->id}/stages/{$stage->id}", $this->headers)
        ->assertOk()
        ->assertJsonPath('id', $stage->id)
        ->assertJsonStructure(['id', 'pipeline_id', 'name', 'color', 'order_index', 'is_won', 'is_lost', 'created_at', 'updated_at']);
});

test('show returns 404 for stage from different pipeline', function () {
    $otherPipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    $stage = CrmPipelineStage::factory()->create(['pipeline_id' => $otherPipeline->id]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/crm/pipelines/{$this->pipeline->id}/stages/{$stage->id}", $this->headers)
        ->assertNotFound();
});

// --- Update ---

test('update modifies stage fields', function () {
    $stage = CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id, 'name' => 'Old']);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/crm/pipelines/{$this->pipeline->id}/stages/{$stage->id}", [
            'name' => 'Updated',
            'color' => '#aabbcc',
        ], $this->headers)
        ->assertOk()
        ->assertJsonPath('name', 'Updated')
        ->assertJsonPath('color', '#aabbcc');
});

test('update populates updated_at timestamp', function () {
    $stage = CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id, 'name' => 'Original']);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/crm/pipelines/{$this->pipeline->id}/stages/{$stage->id}", [
            'name' => 'Changed',
        ], $this->headers)
        ->assertOk();

    expect($stage->fresh()->updated_at)->not->toBeNull();
});

// --- Destroy ---

test('destroy deletes stage', function () {
    $stage = CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/crm/pipelines/{$this->pipeline->id}/stages/{$stage->id}", [], $this->headers)
        ->assertNoContent();

    expect(CrmPipelineStage::find($stage->id))->toBeNull();
});

test('destroy returns 422 when stage has deals', function () {
    $stage = CrmPipelineStage::factory()->create(['pipeline_id' => $this->pipeline->id]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $stage->id,
    ]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/crm/pipelines/{$this->pipeline->id}/stages/{$stage->id}", [], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Stage heeft actieve deals en kan niet worden verwijderd.');
});
