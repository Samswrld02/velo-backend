<?php

use App\Enums\AppRole;
use App\Models\EmailBlockPattern;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any org member', function () {
    expect($this->user->can('viewAny', EmailBlockPattern::class))->toBeTrue();
});

test('view is allowed for any org member', function () {
    $pattern = EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'spam@example.com',
        'match_type' => 'exact',
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    expect($this->user->can('view', $pattern))->toBeTrue();
});

test('create is denied for regular users', function () {
    expect($this->user->can('create', EmailBlockPattern::class))->toBeFalse();
});

test('update is denied for regular users', function () {
    $pattern = EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'spam@example.com',
        'match_type' => 'exact',
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    expect($this->user->can('update', $pattern))->toBeFalse();
});

test('delete is denied for regular users', function () {
    $pattern = EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'spam@example.com',
        'match_type' => 'exact',
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    expect($this->user->can('delete', $pattern))->toBeFalse();
});

test('admin bypasses all email block pattern policy checks', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $pattern = EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'spam@example.com',
        'match_type' => 'exact',
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    expect($admin->can('create', EmailBlockPattern::class))->toBeTrue();
    expect($admin->can('update', $pattern))->toBeTrue();
    expect($admin->can('delete', $pattern))->toBeTrue();
});
