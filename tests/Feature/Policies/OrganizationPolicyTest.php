<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any authenticated user', function () {
    expect($this->user->can('viewAny', Organization::class))->toBeTrue();
});

test('view is allowed for any authenticated user', function () {
    expect($this->user->can('view', $this->org))->toBeTrue();
});

test('create is denied for non-admin users', function () {
    expect($this->user->can('create', Organization::class))->toBeFalse();
});

test('update is denied for non-admin users', function () {
    expect($this->user->can('update', $this->org))->toBeFalse();
});

test('delete is denied for non-admin users', function () {
    expect($this->user->can('delete', $this->org))->toBeFalse();
});

test('admin can create, update, and delete organizations', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    expect($admin->can('create', Organization::class))->toBeTrue();
    expect($admin->can('update', $this->org))->toBeTrue();
    expect($admin->can('delete', $this->org))->toBeTrue();
});
