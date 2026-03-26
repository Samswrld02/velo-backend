<?php

use App\Enums\AppRole;
use App\Models\CrmPipeline;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any org member', function () {
    expect($this->user->can('viewAny', CrmPipeline::class))->toBeTrue();
});

test('view is allowed for any org member', function () {
    $pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);

    expect($this->user->can('view', $pipeline))->toBeTrue();
});

test('create is denied for regular users', function () {
    expect($this->user->can('create', CrmPipeline::class))->toBeFalse();
});

test('update is denied for regular users', function () {
    $pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);

    expect($this->user->can('update', $pipeline))->toBeFalse();
});

test('delete is denied for regular users', function () {
    $pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);

    expect($this->user->can('delete', $pipeline))->toBeFalse();
});

test('admin bypasses all crm pipeline policy checks', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $pipeline = CrmPipeline::factory()->create(['organization_id' => $this->org->id]);

    expect($admin->can('create', CrmPipeline::class))->toBeTrue();
    expect($admin->can('update', $pipeline))->toBeTrue();
    expect($admin->can('delete', $pipeline))->toBeTrue();
});
