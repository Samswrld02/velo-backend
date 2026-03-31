<?php

use App\Http\Resources\CrmDealResource;
use App\Models\CrmDeal;
use App\Models\CrmPipelineStage;
use Illuminate\Http\Request;

test('days_since_activity returns number of days since stage_changed_at', function () {
    $stage = CrmPipelineStage::factory()->create();

    $deal = CrmDeal::factory()->create([
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(10),
    ]);
    $deal->load('stage');

    $resource = (new CrmDealResource($deal))->toArray(new Request);

    expect($resource['days_since_activity'])->toBe(10);
});

test('days_since_activity returns null when stage_changed_at is null', function () {
    $stage = CrmPipelineStage::factory()->create();

    $deal = CrmDeal::factory()->make([
        'stage_id' => $stage->id,
        'stage_changed_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $deal->setRelation('stage', $stage);

    $resource = (new CrmDealResource($deal))->toArray(new Request);

    expect($resource['days_since_activity'])->toBeNull();
});

test('is_rotting is true when days exceed rotting_days threshold', function () {
    $stage = CrmPipelineStage::factory()->create();

    $deal = CrmDeal::factory()->create([
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);
    $deal->load('stage');

    $resource = (new CrmDealResource($deal))->toArray(new Request);

    expect($resource['is_rotting'])->toBeTrue();
    expect($resource['days_since_activity'])->toBe(20);
});

test('is_rotting is false for deal in won stage', function () {
    $stage = CrmPipelineStage::factory()->won()->create();

    $deal = CrmDeal::factory()->create([
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);
    $deal->load('stage');

    $resource = (new CrmDealResource($deal))->toArray(new Request);

    expect($resource['is_rotting'])->toBeFalse();
});

test('days_since_activity returns null for deal in won stage', function () {
    $stage = CrmPipelineStage::factory()->won()->create();

    $deal = CrmDeal::factory()->create([
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);
    $deal->load('stage');

    $resource = (new CrmDealResource($deal))->toArray(new Request);

    expect($resource['days_since_activity'])->toBeNull();
});

test('days_since_activity returns null for deal in lost stage', function () {
    $stage = CrmPipelineStage::factory()->lost()->create();

    $deal = CrmDeal::factory()->create([
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(15),
        'rotting_days' => 14,
    ]);
    $deal->load('stage');

    $resource = (new CrmDealResource($deal))->toArray(new Request);

    expect($resource['days_since_activity'])->toBeNull();
});
