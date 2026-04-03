<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\SavedView;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any user', function () {
    expect($this->user->can('viewAny', SavedView::class))->toBeTrue();
});

test('view is allowed for the owner', function () {
    $view = SavedView::factory()->create([
        'organization_id' => $this->org->id,
        'user_id' => $this->user->id,
    ]);

    expect($this->user->can('view', $view))->toBeTrue();
});

test('view is denied for non-owner', function () {
    $otherUser = User::factory()->create();

    $view = SavedView::factory()->create([
        'organization_id' => $this->org->id,
        'user_id' => $otherUser->id,
    ]);

    expect($this->user->can('view', $view))->toBeFalse();
});

test('create is allowed for any user', function () {
    expect($this->user->can('create', SavedView::class))->toBeTrue();
});

test('update is allowed for the owner', function () {
    $view = SavedView::factory()->create([
        'organization_id' => $this->org->id,
        'user_id' => $this->user->id,
    ]);

    expect($this->user->can('update', $view))->toBeTrue();
});

test('update is denied for non-owner', function () {
    $otherUser = User::factory()->create();

    $view = SavedView::factory()->create([
        'organization_id' => $this->org->id,
        'user_id' => $otherUser->id,
    ]);

    expect($this->user->can('update', $view))->toBeFalse();
});

test('delete is allowed for the owner', function () {
    $view = SavedView::factory()->create([
        'organization_id' => $this->org->id,
        'user_id' => $this->user->id,
    ]);

    expect($this->user->can('delete', $view))->toBeTrue();
});

test('delete is denied for non-owner', function () {
    $otherUser = User::factory()->create();

    $view = SavedView::factory()->create([
        'organization_id' => $this->org->id,
        'user_id' => $otherUser->id,
    ]);

    expect($this->user->can('delete', $view))->toBeFalse();
});

test('view is allowed for non-owner when view is shared', function () {
    $otherUser = User::factory()->create();

    $view = SavedView::factory()->shared()->create([
        'organization_id' => $this->org->id,
        'user_id' => $otherUser->id,
    ]);

    expect($this->user->can('view', $view))->toBeTrue();
});

test('share is allowed for the owner', function () {
    $view = SavedView::factory()->create([
        'organization_id' => $this->org->id,
        'user_id' => $this->user->id,
    ]);

    expect($this->user->can('share', $view))->toBeTrue();
});

test('share is denied for non-owner', function () {
    $otherUser = User::factory()->create();

    $view = SavedView::factory()->create([
        'organization_id' => $this->org->id,
        'user_id' => $otherUser->id,
    ]);

    expect($this->user->can('share', $view))->toBeFalse();
});

test('admin bypasses all saved view policy checks', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $otherUser = User::factory()->create();

    $view = SavedView::factory()->create([
        'organization_id' => $this->org->id,
        'user_id' => $otherUser->id,
    ]);

    expect($admin->can('view', $view))->toBeTrue();
    expect($admin->can('update', $view))->toBeTrue();
    expect($admin->can('delete', $view))->toBeTrue();
});
