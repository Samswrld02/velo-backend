<?php

use App\Enums\AppRole;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);

    $this->inbox = Inbox::factory()->for($this->org)->create();
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->admin->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

it('returns 401 for unauthenticated request', function (): void {
    $this->patchJson("/api/v1/inboxes/{$this->inbox->id}/discord", [
        'discord_webhook_url' => 'https://discord.com/api/webhooks/123/abc',
    ], $this->headers)->assertUnauthorized();
});

it('returns 403 for non-admin user', function (): void {
    $this->actingAs($this->user)
        ->patchJson("/api/v1/inboxes/{$this->inbox->id}/discord", [
            'discord_webhook_url' => 'https://discord.com/api/webhooks/123/abc',
        ], $this->headers)
        ->assertForbidden();
});

it('returns 404 for cross-org inbox', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->for($otherOrg)->create();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$otherInbox->id}/discord", [
            'discord_webhook_url' => 'https://discord.com/api/webhooks/123/abc',
        ], $this->headers)
        ->assertNotFound();
});

it('updates discord_webhook_url for admin', function (): void {
    $webhookUrl = 'https://discord.com/api/webhooks/123/abc';

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$this->inbox->id}/discord", [
            'discord_webhook_url' => $webhookUrl,
        ], $this->headers)
        ->assertOk()
        ->assertJsonPath('discord_webhook_url', $webhookUrl);

    expect($this->inbox->fresh()->discord_webhook_url)->toBe($webhookUrl);
});

it('updates discord_log_webhook_url for admin', function (): void {
    $logUrl = 'https://discord.com/api/webhooks/456/def';

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$this->inbox->id}/discord", [
            'discord_log_webhook_url' => $logUrl,
        ], $this->headers)
        ->assertOk()
        ->assertJsonPath('discord_log_webhook_url', $logUrl);

    expect($this->inbox->fresh()->discord_log_webhook_url)->toBe($logUrl);
});

it('clears webhook URL when passing null', function (): void {
    $this->inbox->update(['discord_webhook_url' => 'https://discord.com/api/webhooks/old/token']);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$this->inbox->id}/discord", [
            'discord_webhook_url' => null,
        ], $this->headers)
        ->assertOk()
        ->assertJsonPath('discord_webhook_url', null);

    expect($this->inbox->fresh()->discord_webhook_url)->toBeNull();
});

it('returns 422 for invalid URL format', function (): void {
    $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$this->inbox->id}/discord", [
            'discord_webhook_url' => 'not-a-url',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['discord_webhook_url']);
});

it('updates both webhook URLs simultaneously', function (): void {
    $mainUrl = 'https://discord.com/api/webhooks/main/token';
    $logUrl = 'https://discord.com/api/webhooks/log/token';

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$this->inbox->id}/discord", [
            'discord_webhook_url' => $mainUrl,
            'discord_log_webhook_url' => $logUrl,
        ], $this->headers)
        ->assertOk();

    $inbox = $this->inbox->fresh();
    expect($inbox->discord_webhook_url)->toBe($mainUrl);
    expect($inbox->discord_log_webhook_url)->toBe($logUrl);
});
