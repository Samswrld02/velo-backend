<?php

use App\Enums\AppRole;
use App\Models\CrmDeal;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any org member', function () {
    expect($this->user->can('viewAny', CrmDeal::class))->toBeTrue();
});

test('view is allowed for any org member', function () {
    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'owner_id' => $this->user->id,
    ]);

    expect($this->user->can('view', $deal))->toBeTrue();
});

test('create is allowed for any org member', function () {
    expect($this->user->can('create', CrmDeal::class))->toBeTrue();
});

test('update is allowed for any org member', function () {
    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'owner_id' => $this->user->id,
    ]);

    expect($this->user->can('update', $deal))->toBeTrue();
});

test('delete is allowed for the owner', function () {
    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'owner_id' => $this->user->id,
    ]);

    expect($this->user->can('delete', $deal))->toBeTrue();
});

test('delete is denied for non-owner', function () {
    $otherUser = User::factory()->create();

    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'owner_id' => $otherUser->id,
    ]);

    expect($this->user->can('delete', $deal))->toBeFalse();
});

test('admin bypasses all crm deal policy checks', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $otherUser = User::factory()->create();

    $deal = CrmDeal::factory()->create([
        'organization_id' => $this->org->id,
        'owner_id' => $otherUser->id,
    ]);

    expect($admin->can('delete', $deal))->toBeTrue();
});
