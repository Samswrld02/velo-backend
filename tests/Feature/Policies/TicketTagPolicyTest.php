<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\TicketTag;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any org member', function () {
    expect($this->user->can('viewAny', TicketTag::class))->toBeTrue();
});

test('view is allowed for any org member', function () {
    $tag = TicketTag::create([
        'organization_id' => $this->org->id,
        'name' => 'urgent',
        'color' => '#ff0000',
    ]);

    expect($this->user->can('view', $tag))->toBeTrue();
});

test('create is allowed for any org member', function () {
    expect($this->user->can('create', TicketTag::class))->toBeTrue();
});

test('update is denied for regular users', function () {
    $tag = TicketTag::create([
        'organization_id' => $this->org->id,
        'name' => 'urgent',
        'color' => '#ff0000',
    ]);

    expect($this->user->can('update', $tag))->toBeFalse();
});

test('delete is denied for regular users', function () {
    $tag = TicketTag::create([
        'organization_id' => $this->org->id,
        'name' => 'urgent',
        'color' => '#ff0000',
    ]);

    expect($this->user->can('delete', $tag))->toBeFalse();
});

test('admin bypasses all ticket tag policy checks', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $tag = TicketTag::create([
        'organization_id' => $this->org->id,
        'name' => 'urgent',
        'color' => '#ff0000',
    ]);

    expect($admin->can('update', $tag))->toBeTrue();
    expect($admin->can('delete', $tag))->toBeTrue();
});
