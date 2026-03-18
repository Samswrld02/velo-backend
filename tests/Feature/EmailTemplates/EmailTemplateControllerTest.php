<?php

use App\Enums\AppRole;
use App\Models\EmailTemplate;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->admin->id]);
});

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/email-templates', ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

test('missing org header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/email-templates')
        ->assertStatus(422);
});

test('index returns org templates and global templates', function () {
    $orgTemplate = EmailTemplate::factory()->for($this->org)->create(['name' => 'Org Template']);
    $globalTemplate = EmailTemplate::factory()->global()->create(['name' => 'Global Template']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/email-templates', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(2);

    $ids = collect($response->json())->pluck('id')->all();
    expect($ids)->toContain($orgTemplate->id)
        ->toContain($globalTemplate->id);
});

test('index excludes other org templates', function () {
    EmailTemplate::factory()->for($this->org)->create();

    $otherOrg = Organization::factory()->create();
    EmailTemplate::factory()->for($otherOrg)->create();

    $this->actingAs($this->user)
        ->getJson('/api/v1/email-templates', ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonCount(1);
});

test('index orders by name', function () {
    EmailTemplate::factory()->for($this->org)->create(['name' => 'Zebra']);
    EmailTemplate::factory()->for($this->org)->create(['name' => 'Alpha']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/email-templates', ['X-Organization-Id' => $this->org->id]);

    $names = collect($response->json())->pluck('name')->all();
    expect($names)->toBe(['Alpha', 'Zebra']);
});

test('show returns org template', function () {
    $template = EmailTemplate::factory()->for($this->org)->create();

    $this->actingAs($this->user)
        ->getJson("/api/v1/email-templates/{$template->id}", ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('id', $template->id)
        ->assertJsonPath('name', $template->name);
});

test('show returns global template', function () {
    $template = EmailTemplate::factory()->global()->create();

    $this->actingAs($this->user)
        ->getJson("/api/v1/email-templates/{$template->id}", ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('id', $template->id);
});

test('show cross-org template returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $template = EmailTemplate::factory()->for($otherOrg)->create();

    $this->actingAs($this->user)
        ->getJson("/api/v1/email-templates/{$template->id}", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('store creates template with 201 for admin', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/email-templates', [
            'name' => 'Welkomstbericht',
            'subject' => 'Ticket {ticket_number}: {subject}',
            'body_html' => '<p>Beste {requester_name}, bedankt voor uw bericht.</p>',
            'available_variables' => ['ticket_number', 'subject', 'requester_name'],
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('name', 'Welkomstbericht')
        ->assertJsonPath('organization_id', $this->org->id)
        ->assertJsonPath('available_variables', ['ticket_number', 'subject', 'requester_name']);
});

test('store rejects non-admin with 403', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/email-templates', [
            'name' => 'Test',
            'subject' => 'Test',
            'body_html' => '<p>Test</p>',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

test('store validates required fields', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/email-templates', [], ['X-Organization-Id' => $this->org->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'subject', 'body_html']);
});

test('store sets organization_id automatically', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/email-templates', [
            'name' => 'Auto-org',
            'subject' => 'Subject',
            'body_html' => '<p>Body</p>',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    $template = EmailTemplate::withoutGlobalScopes()
        ->where('name', 'Auto-org')
        ->first();

    expect($template->organization_id)->toBe($this->org->id);
});

test('update modifies template for admin', function () {
    $template = EmailTemplate::factory()->for($this->org)->create();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/email-templates/{$template->id}", [
            'name' => 'Bijgewerkt',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('name', 'Bijgewerkt');
});

test('update rejects non-admin with 403', function () {
    $template = EmailTemplate::factory()->for($this->org)->create();

    $this->actingAs($this->user)
        ->patchJson("/api/v1/email-templates/{$template->id}", [
            'name' => 'Bijgewerkt',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

test('update cross-org template returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $template = EmailTemplate::factory()->for($otherOrg)->create();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/email-templates/{$template->id}", [
            'name' => 'Hacked',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('destroy deletes template and returns 204 for admin', function () {
    $template = EmailTemplate::factory()->for($this->org)->create();

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/email-templates/{$template->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    expect(EmailTemplate::withoutGlobalScopes()->find($template->id))->toBeNull();
});

test('destroy rejects non-admin with 403', function () {
    $template = EmailTemplate::factory()->for($this->org)->create();

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/email-templates/{$template->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

test('destroy cross-org template returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $template = EmailTemplate::factory()->for($otherOrg)->create();

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/email-templates/{$template->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('destroy sets default_email_template_id to null on organization', function () {
    $template = EmailTemplate::factory()->for($this->org)->create();
    $this->org->update(['default_email_template_id' => $template->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/email-templates/{$template->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    expect($this->org->fresh()->default_email_template_id)->toBeNull();
});

test('admin can update global template', function () {
    $template = EmailTemplate::factory()->global()->create();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/email-templates/{$template->id}", [
            'name' => 'Bijgewerkt globaal',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('name', 'Bijgewerkt globaal');
});

test('admin can delete global template', function () {
    $template = EmailTemplate::factory()->global()->create();

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/email-templates/{$template->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    expect(EmailTemplate::withoutGlobalScopes()->find($template->id))->toBeNull();
});

test('resource includes all expected fields', function () {
    $template = EmailTemplate::factory()->for($this->org)->create([
        'name' => 'Volledig',
        'subject' => 'Re: {subject}',
        'body_html' => '<p>{reaction}</p>',
        'body_text' => 'Tekst versie',
        'available_variables' => ['subject', 'reaction'],
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/email-templates/{$template->id}", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonStructure([
            'id', 'name', 'subject', 'body_html', 'body_text',
            'organization_id', 'available_variables', 'created_at', 'updated_at',
        ])
        ->assertJsonPath('body_text', 'Tekst versie')
        ->assertJsonPath('available_variables', ['subject', 'reaction']);
});
