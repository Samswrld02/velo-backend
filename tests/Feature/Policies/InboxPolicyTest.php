<?php

use App\Enums\AppRole;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any authenticated user', function () {
    expect($this->user->can('viewAny', Inbox::class))->toBeTrue();
});

test('view is allowed for inbox members', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    expect($this->user->can('view', $this->inbox))->toBeTrue();
});

test('view is denied for non-inbox members', function () {
    expect($this->user->can('view', $this->inbox))->toBeFalse();
});

test('create is denied for non-admin users', function () {
    expect($this->user->can('create', Inbox::class))->toBeFalse();
});

test('update is denied for non-admin users', function () {
    expect($this->user->can('update', $this->inbox))->toBeFalse();
});

test('delete is denied for non-admin users', function () {
    expect($this->user->can('delete', $this->inbox))->toBeFalse();
});

test('admin can create, update, and delete inboxes', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    expect($admin->can('create', Inbox::class))->toBeTrue();
    expect($admin->can('update', $this->inbox))->toBeTrue();
    expect($admin->can('delete', $this->inbox))->toBeTrue();
});

test('admin can view inboxes without inbox membership', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    expect($admin->can('view', $this->inbox))->toBeTrue();
});
