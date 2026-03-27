<?php

use App\Enums\AppRole;
use App\Models\CrmActivity;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any org member', function () {
    expect($this->user->can('viewAny', CrmActivity::class))->toBeTrue();
});

test('view is allowed for any org member', function () {
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->user->id,
    ]);

    expect($this->user->can('view', $activity))->toBeTrue();
});

test('create is allowed for any org member', function () {
    expect($this->user->can('create', CrmActivity::class))->toBeTrue();
});

test('update is allowed for the creator', function () {
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->user->id,
    ]);

    expect($this->user->can('update', $activity))->toBeTrue();
});

test('update is denied for non-creator', function () {
    $otherUser = User::factory()->create();

    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $otherUser->id,
    ]);

    expect($this->user->can('update', $activity))->toBeFalse();
});

test('delete is allowed for the creator', function () {
    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->user->id,
    ]);

    expect($this->user->can('delete', $activity))->toBeTrue();
});

test('delete is denied for non-creator', function () {
    $otherUser = User::factory()->create();

    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $otherUser->id,
    ]);

    expect($this->user->can('delete', $activity))->toBeFalse();
});

test('admin bypasses all crm activity policy checks', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $otherUser = User::factory()->create();

    $activity = CrmActivity::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $otherUser->id,
    ]);

    expect($admin->can('update', $activity))->toBeTrue();
    expect($admin->can('delete', $activity))->toBeTrue();
});
