<?php

use App\Models\User;

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost');
});

test('it logs out successfully', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/api/v1/logout')
        ->assertNoContent();
});

test('it returns 401 when unauthenticated', function () {
    $this->postJson('/api/v1/logout')
        ->assertUnauthorized();
});
