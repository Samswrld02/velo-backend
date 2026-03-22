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

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id, 'name' => 'Sales']);
    $this->leadStage = CrmPipelineStage::factory()->create([
        'pipeline_id' => $this->pipeline->id,
        'name' => 'Lead',
        'order_index' => 0,
    ]);
    $this->negotiationStage = CrmPipelineStage::factory()->create([
        'pipeline_id' => $this->pipeline->id,
        'name' => 'Negotiation',
        'order_index' => 1,
    ]);
    $this->wonStage = CrmPipelineStage::factory()->won()->create([
        'pipeline_id' => $this->pipeline->id,
        'name' => 'Won',
        'order_index' => 2,
    ]);
    $this->lostStage = CrmPipelineStage::factory()->lost()->create([
        'pipeline_id' => $this->pipeline->id,
        'name' => 'Lost',
        'order_index' => 3,
    ]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Auth & Middleware ---

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/crm/analytics', $this->headers)
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics')
        ->assertStatus(422);
});

// --- Empty State ---

test('returns pipelines with empty stages and empty by_owner when no deals exist', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $response->assertOk()
        ->assertJsonPath('by_owner', []);

    $pipeline = $response->json('pipelines.0');
    expect($pipeline['id'])->toBe($this->pipeline->id);
    expect($pipeline['name'])->toBe('Sales');
    expect($pipeline['is_default'])->toBeBool();
    expect(count($pipeline['stages']))->toBe(4);

    // All stages should have zero deals
    foreach ($pipeline['stages'] as $stage) {
        expect($stage['deal_count'])->toBe(0);
        expect($stage['total_value'])->toEqual(0.0);
        expect($stage['avg_dwell_days'])->toBeNull();
    }
});

// --- Funnel ---

test('funnel returns stage counts and total values', function () {
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'value' => 1000.00,
        'stage_changed_at' => now()->subDays(2),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'value' => 2000.00,
        'stage_changed_at' => now()->subDays(1),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->negotiationStage->id,
        'value' => 5000.00,
        'stage_changed_at' => now()->subDays(3),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $response->assertOk();

    $pipeline = $response->json('pipelines.0');
    expect($pipeline['id'])->toBe($this->pipeline->id);
    expect($pipeline['name'])->toBe('Sales');

    $leadStage = collect($pipeline['stages'])->firstWhere('name', 'Lead');
    expect($leadStage['deal_count'])->toBe(2);
    expect($leadStage['total_value'])->toEqual(3000.0);
    expect($leadStage['is_won'])->toBeFalse();
    expect($leadStage['is_lost'])->toBeFalse();

    $negotiationStage = collect($pipeline['stages'])->firstWhere('name', 'Negotiation');
    expect($negotiationStage['deal_count'])->toBe(1);
    expect($negotiationStage['total_value'])->toEqual(5000.0);
});

test('funnel stages are ordered by order_index', function () {
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->negotiationStage->id,
        'stage_changed_at' => now(),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'stage_changed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $stages = $response->json('pipelines.0.stages');
    expect($stages[0]['name'])->toBe('Lead');
    expect($stages[1]['name'])->toBe('Negotiation');
});

test('funnel includes all stages even those with zero deals', function () {
    // Only add deals to the Lead stage — other stages should still appear
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'value' => 500.00,
        'stage_changed_at' => now()->subDays(1),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $response->assertOk();

    $stages = $response->json('pipelines.0.stages');
    // All 4 stages (Lead, Negotiation, Won, Lost) must appear
    expect(count($stages))->toBe(4);

    $stageNames = collect($stages)->pluck('name')->all();
    expect($stageNames)->toContain('Lead', 'Negotiation', 'Won', 'Lost');

    // Lead has 1 deal
    $lead = collect($stages)->firstWhere('name', 'Lead');
    expect($lead['deal_count'])->toBe(1);
    expect($lead['total_value'])->toEqual(500.0);

    // Other stages have 0 deals
    $negotiation = collect($stages)->firstWhere('name', 'Negotiation');
    expect($negotiation['deal_count'])->toBe(0);
    expect($negotiation['total_value'])->toEqual(0.0);

    $won = collect($stages)->firstWhere('name', 'Won');
    expect($won['deal_count'])->toBe(0);

    $lost = collect($stages)->firstWhere('name', 'Lost');
    expect($lost['deal_count'])->toBe(0);
});

test('funnel calculates avg_dwell_days for deals in stage', function () {
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'stage_changed_at' => now()->subDays(4),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'stage_changed_at' => now()->subDays(6),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $leadStage = collect($response->json('pipelines.0.stages'))->firstWhere('name', 'Lead');
    // Average of 4 and 6 days = 5.0 days
    expect($leadStage['avg_dwell_days'])->toEqual(5.0);
});

// --- Velocity ---

test('velocity returns won lost and open counts with win rate', function () {
    CrmDeal::factory()->count(2)->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->wonStage->id,
        'stage_changed_at' => now(),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->lostStage->id,
        'stage_changed_at' => now(),
    ]);
    CrmDeal::factory()->count(3)->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'stage_changed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $velocity = $response->json('pipelines.0.velocity');
    expect($velocity['won_count'])->toBe(2);
    expect($velocity['lost_count'])->toBe(1);
    expect($velocity['open_count'])->toBe(3);
    // 2 / (2+1) = 0.67
    expect($velocity['win_rate'])->toEqual(0.67);
});

test('velocity calculates avg_days_to_close for won deals', function () {
    // Won deal: created 10 days ago, moved to won stage 3 days ago => 7 days to close
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->wonStage->id,
        'created_at' => now()->subDays(10),
        'stage_changed_at' => now()->subDays(3),
    ]);
    // Won deal: created 20 days ago, moved to won stage 6 days ago => 14 days to close
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->wonStage->id,
        'created_at' => now()->subDays(20),
        'stage_changed_at' => now()->subDays(6),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $velocity = $response->json('pipelines.0.velocity');
    // Average of 7 and 14 = 10.5 days
    expect($velocity['avg_days_to_close'])->toEqual(10.5);
});

test('velocity returns null avg_days_to_close when no won deals', function () {
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'stage_changed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $velocity = $response->json('pipelines.0.velocity');
    expect($velocity['avg_days_to_close'])->toBeNull();
    expect($velocity['win_rate'])->toBeNull();
});

// --- By Owner ---

test('by_owner returns per-owner deal counts and values', function () {
    $owner1 = User::factory()->create(['name' => 'Alice']);
    $owner2 = User::factory()->create(['name' => 'Bob']);

    CrmDeal::factory()->count(2)->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'owner_id' => $owner1->id,
        'value' => 1000.00,
        'stage_changed_at' => now(),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->wonStage->id,
        'owner_id' => $owner1->id,
        'value' => 5000.00,
        'stage_changed_at' => now(),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->lostStage->id,
        'owner_id' => $owner2->id,
        'value' => 3000.00,
        'stage_changed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $byOwner = $response->json('by_owner');
    expect(count($byOwner))->toBe(2);

    $alice = collect($byOwner)->firstWhere('owner_name', 'Alice');
    expect($alice['deal_count'])->toBe(3);
    expect($alice['total_value'])->toEqual(7000.0);
    expect($alice['won_count'])->toBe(1);
    expect($alice['open_count'])->toBe(2);
    expect($alice['lost_count'])->toBe(0);

    $bob = collect($byOwner)->firstWhere('owner_name', 'Bob');
    expect($bob['deal_count'])->toBe(1);
    expect($bob['total_value'])->toEqual(3000.0);
    expect($bob['lost_count'])->toBe(1);
});

test('by_owner calculates win rate per owner', function () {
    $owner = User::factory()->create();

    CrmDeal::factory()->count(3)->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->wonStage->id,
        'owner_id' => $owner->id,
        'stage_changed_at' => now(),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->lostStage->id,
        'owner_id' => $owner->id,
        'stage_changed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $ownerData = $response->json('by_owner.0');
    // 3 / (3+1) = 0.75
    expect($ownerData['win_rate'])->toEqual(0.75);
});

test('deals without owner are excluded from by_owner', function () {
    $owner = User::factory()->create(['name' => 'Charlie']);

    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'owner_id' => null,
        'value' => 2000.00,
        'stage_changed_at' => now(),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'owner_id' => $owner->id,
        'value' => 3000.00,
        'stage_changed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $byOwner = $response->json('by_owner');
    // Only the owned deal should appear; null-owner deal is excluded
    expect(count($byOwner))->toBe(1);
    expect($byOwner[0]['owner_id'])->toBe($owner->id);
    expect($byOwner[0]['owner_name'])->toBe('Charlie');
    expect($byOwner[0]['deal_count'])->toBe(1);
});

// --- Pipeline Filter ---

test('pipeline_id query param filters to single pipeline', function () {
    $otherPipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id, 'name' => 'Support']);
    $otherStage = CrmPipelineStage::factory()->create(['pipeline_id' => $otherPipeline->id]);

    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'stage_changed_at' => now(),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $otherPipeline->id,
        'stage_id' => $otherStage->id,
        'stage_changed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/crm/analytics?pipeline_id={$this->pipeline->id}", $this->headers);

    $response->assertOk();
    expect(count($response->json('pipelines')))->toBe(1);
    expect($response->json('pipelines.0.id'))->toBe($this->pipeline->id);
});

test('pipeline_id filter also scopes by_owner and velocity', function () {
    $otherPipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);
    $otherStage = CrmPipelineStage::factory()->create(['pipeline_id' => $otherPipeline->id]);
    $owner = User::factory()->create();

    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->wonStage->id,
        'owner_id' => $owner->id,
        'value' => 1000.00,
        'stage_changed_at' => now(),
    ]);
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $otherPipeline->id,
        'stage_id' => $otherStage->id,
        'owner_id' => $owner->id,
        'value' => 9000.00,
        'stage_changed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/crm/analytics?pipeline_id={$this->pipeline->id}", $this->headers);

    // by_owner should only include deals from the filtered pipeline
    $ownerData = $response->json('by_owner.0');
    expect($ownerData['deal_count'])->toBe(1);
    expect($ownerData['total_value'])->toEqual(1000.0);

    // velocity should only include deals from the filtered pipeline
    $velocity = $response->json('pipelines.0.velocity');
    expect($velocity['won_count'])->toBe(1);
});

// --- Cross-Org Isolation ---

test('deals from other organizations are excluded', function () {
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'value' => 1000.00,
        'stage_changed_at' => now(),
    ]);

    // Other org deal
    CrmDeal::factory()->create();

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $response->assertOk();
    expect(count($response->json('pipelines')))->toBe(1);
    $leadStage = collect($response->json('pipelines.0.stages'))->firstWhere('name', 'Lead');
    expect($leadStage['deal_count'])->toBe(1);
});

// --- Response Structure ---

test('response has correct structure', function () {
    CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'pipeline_id' => $this->pipeline->id,
        'stage_id' => $this->leadStage->id,
        'owner_id' => $this->user->id,
        'stage_changed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/crm/analytics', $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            'pipelines' => [
                [
                    'id',
                    'name',
                    'is_default',
                    'stages' => [
                        [
                            'id',
                            'name',
                            'order_index',
                            'is_won',
                            'is_lost',
                            'color',
                            'deal_count',
                            'total_value',
                            'avg_dwell_days',
                        ],
                    ],
                    'velocity' => [
                        'won_count',
                        'lost_count',
                        'open_count',
                        'win_rate',
                        'avg_days_to_close',
                    ],
                ],
            ],
            'by_owner' => [
                [
                    'owner_id',
                    'owner_name',
                    'deal_count',
                    'total_value',
                    'won_count',
                    'lost_count',
                    'open_count',
                    'win_rate',
                ],
            ],
        ]);
});
