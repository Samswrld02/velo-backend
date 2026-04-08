<?php

use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Services\OrganizationSignatureService;
use App\Services\TemplateVariableService;

beforeEach(function () {
    $this->service = new OrganizationSignatureService(new TemplateVariableService);

    $this->user = User::factory()->create([
        'name' => 'Jan de Vries',
        'email' => 'jan@example.com',
        'email_signature' => '<p>Legacy signature</p>',
        'function_title' => 'Support Engineer',
        'phone' => '+31600000000',
    ]);

    $this->org = Organization::factory()->create([
        'signature_template' => null,
    ]);

    OrganizationUser::create([
        'organization_id' => $this->org->id,
        'user_id' => $this->user->id,
    ]);
});

test('returns per-org override when set', function () {
    OrganizationUser::where('organization_id', $this->org->id)
        ->where('user_id', $this->user->id)
        ->update(['email_signature' => '<p>Per-org override</p>']);

    $this->org->update(['signature_template' => '<p>{name}</p>']);

    $result = $this->service->resolve($this->user, $this->org);

    expect($result)->toBe('<p>Per-org override</p>');
});

test('returns resolved template when per-org override is absent', function () {
    $this->org->update([
        'signature_template' => '<p>{name} | {function} | {email} | {phone}</p>',
    ]);

    $result = $this->service->resolve($this->user, $this->org);

    expect($result)->toBe('<p>Jan de Vries | Support Engineer | jan@example.com | +31600000000</p>');
});

test('returns legacy email_signature when both override and template absent', function () {
    $result = $this->service->resolve($this->user, $this->org);

    expect($result)->toBe('<p>Legacy signature</p>');
});

test('returns null when all signature sources absent', function () {
    $this->user->update(['email_signature' => null]);

    $result = $this->service->resolve($this->user, $this->org);

    expect($result)->toBeNull();
});

test('template resolves with empty strings for missing user fields', function () {
    $this->user->update(['function_title' => null, 'phone' => null]);

    $this->org->update([
        'signature_template' => '{name} | {function} | {email} | {phone}',
    ]);

    $result = $this->service->resolve($this->user->fresh(), $this->org);

    expect($result)->toBe('Jan de Vries |  | jan@example.com | ');
});
