<?php

use App\Enums\AppRole;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Config;

beforeEach(function () {
    // Switch to reverb broadcaster for channel auth testing.
    // The null broadcaster (phpunit.xml default) always returns 200.
    Config::set('broadcasting.default', 'reverb');
    Config::set('broadcasting.connections.reverb', [
        'driver' => 'reverb',
        'key' => 'test-key',
        'secret' => 'test-secret',
        'app_id' => 'test-app',
        'options' => [
            'host' => 'localhost',
            'port' => 8080,
            'scheme' => 'http',
            'useTLS' => false,
        ],
    ]);

    // Reset broadcast manager so channel definitions register on the new driver.
    $this->app->forgetInstance(BroadcastManager::class);
    require base_path('routes/channels.php');

    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $contact->id,
    ]);
});

// --- org.{orgId} channel ---

test('org channel allows org member', function () {
    $this->actingAs($this->user)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-org.'.$this->org->id,
            'socket_id' => '12345.67890',
        ])
        ->assertOk();
});

test('org channel allows admin without org membership', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $this->actingAs($admin)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-org.'.$this->org->id,
            'socket_id' => '12345.67890',
        ])
        ->assertOk();
});

test('org channel rejects non-member', function () {
    $stranger = User::factory()->create();
    UserRole::create(['user_id' => $stranger->id, 'role' => AppRole::User]);

    $this->actingAs($stranger)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-org.'.$this->org->id,
            'socket_id' => '12345.67890',
        ])
        ->assertForbidden();
});

// --- ticket.{ticketId} channel ---

test('ticket channel allows inbox member', function () {
    $this->actingAs($this->user)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-ticket.'.$this->ticket->id,
            'socket_id' => '12345.67890',
        ])
        ->assertOk();
});

test('ticket channel allows admin', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $this->actingAs($admin)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-ticket.'.$this->ticket->id,
            'socket_id' => '12345.67890',
        ])
        ->assertOk();
});

test('ticket channel rejects non-inbox-member', function () {
    $stranger = User::factory()->create();
    UserRole::create(['user_id' => $stranger->id, 'role' => AppRole::User]);

    $this->actingAs($stranger)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-ticket.'.$this->ticket->id,
            'socket_id' => '12345.67890',
        ])
        ->assertForbidden();
});

test('ticket channel returns 403 for non-existent ticket', function () {
    $this->actingAs($this->user)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-ticket.00000000-0000-0000-0000-000000000000',
            'socket_id' => '12345.67890',
        ])
        ->assertForbidden();
});

// --- presence-ticket.{ticketId} channel ---

test('presence ticket channel allows inbox member', function () {
    $this->actingAs($this->user)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'presence-ticket.'.$this->ticket->id,
            'socket_id' => '12345.67890',
        ])
        ->assertOk();
});

test('presence ticket channel allows admin', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $this->actingAs($admin)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'presence-ticket.'.$this->ticket->id,
            'socket_id' => '12345.67890',
        ])
        ->assertOk();
});

test('presence ticket channel rejects non-inbox-member', function () {
    $stranger = User::factory()->create();
    UserRole::create(['user_id' => $stranger->id, 'role' => AppRole::User]);

    $this->actingAs($stranger)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'presence-ticket.'.$this->ticket->id,
            'socket_id' => '12345.67890',
        ])
        ->assertForbidden();
});

test('presence ticket channel returns 403 for non-existent ticket', function () {
    $this->actingAs($this->user)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'presence-ticket.00000000-0000-0000-0000-000000000000',
            'socket_id' => '12345.67890',
        ])
        ->assertForbidden();
});

// --- user.{userId} channel ---

test('user channel allows own user', function () {
    $this->actingAs($this->user)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-user.'.$this->user->id,
            'socket_id' => '12345.67890',
        ])
        ->assertOk();
});

test('user channel rejects different user', function () {
    $other = User::factory()->create();

    $this->actingAs($this->user)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-user.'.$other->id,
            'socket_id' => '12345.67890',
        ])
        ->assertForbidden();
});

// --- admin channel ---

test('admin channel allows admin', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $this->actingAs($admin)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-admin',
            'socket_id' => '12345.67890',
        ])
        ->assertOk();
});

test('admin channel rejects non-admin', function () {
    $this->actingAs($this->user)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-admin',
            'socket_id' => '12345.67890',
        ])
        ->assertForbidden();
});
