<?php

use App\Enums\AppRole;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any org member', function () {
    expect($this->user->can('viewAny', Contact::class))->toBeTrue();
});

test('view is allowed for any org member', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    expect($this->user->can('view', $contact))->toBeTrue();
});

test('create is allowed for any org member', function () {
    expect($this->user->can('create', Contact::class))->toBeTrue();
});

test('update is allowed for any org member', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    expect($this->user->can('update', $contact))->toBeTrue();
});

test('delete is denied for regular users', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    expect($this->user->can('delete', $contact))->toBeFalse();
});

test('restore is denied for regular users', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    expect($this->user->can('restore', $contact))->toBeFalse();
});

test('admin can delete contacts', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    expect($admin->can('delete', $contact))->toBeTrue();
});

test('admin can restore contacts', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    expect($admin->can('restore', $contact))->toBeTrue();
});
