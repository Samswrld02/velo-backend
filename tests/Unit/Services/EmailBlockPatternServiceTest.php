<?php

use App\Models\EmailBlockPattern;
use App\Services\EmailBlockPatternService;

beforeEach(function () {
    $this->service = new EmailBlockPatternService;
});

test('contains match is case-insensitive', function () {
    $pattern = new EmailBlockPattern([
        'pattern' => 'NOREPLY',
        'match_type' => 'contains',
        'is_active' => true,
    ]);

    expect($this->service->matches($pattern, 'noreply@example.com', 'Test', ''))->toBeTrue();
    expect($this->service->matches($pattern, 'user@example.com', 'Test', ''))->toBeFalse();
});

test('starts_with match works on combined text', function () {
    $pattern = new EmailBlockPattern([
        'pattern' => 'spam@',
        'match_type' => 'starts_with',
        'is_active' => true,
    ]);

    // Combined text starts with the fromEmail
    expect($this->service->matches($pattern, 'spam@example.com', 'Hello', ''))->toBeTrue();
    expect($this->service->matches($pattern, 'user@example.com', 'Hello', ''))->toBeFalse();
});

test('exact match compares full lowered text', function () {
    $pattern = new EmailBlockPattern([
        'pattern' => "spam@example.com\ntest subject\ntest body",
        'match_type' => 'exact',
        'is_active' => true,
    ]);

    expect($this->service->matches($pattern, 'spam@example.com', 'Test Subject', 'Test Body'))->toBeTrue();
    expect($this->service->matches($pattern, 'other@example.com', 'Test Subject', 'Test Body'))->toBeFalse();
});

test('regex match uses case-insensitive flag', function () {
    $pattern = new EmailBlockPattern([
        'pattern' => 'noreply@.*\.com',
        'match_type' => 'regex',
        'is_active' => true,
    ]);

    // Regex operates on the original (non-lowered) combined text with /i flag
    expect($this->service->matches($pattern, 'NOREPLY@test.com', 'Subject', 'Body'))->toBeTrue();
    expect($this->service->matches($pattern, 'user@test.org', 'Subject', 'Body'))->toBeFalse();
});

test('regex with forward slashes is handled', function () {
    $pattern = new EmailBlockPattern([
        'pattern' => 'http://spam\.com',
        'match_type' => 'regex',
        'is_active' => true,
    ]);

    expect($this->service->matches($pattern, 'user@example.com', 'Visit http://spam.com', ''))->toBeTrue();
});

test('invalid regex returns false without crashing', function () {
    $pattern = new EmailBlockPattern([
        'pattern' => '[invalid regex',
        'match_type' => 'regex',
        'is_active' => true,
    ]);

    expect($this->service->matches($pattern, 'test@example.com', 'Subject', 'Body'))->toBeFalse();
});

test('unknown match_type returns false', function () {
    $pattern = new EmailBlockPattern([
        'pattern' => 'test',
        'match_type' => 'unknown_type',
        'is_active' => true,
    ]);

    expect($this->service->matches($pattern, 'test@example.com', 'Subject', 'Body'))->toBeFalse();
});

test('contains match checks subject and body too', function () {
    $pattern = new EmailBlockPattern([
        'pattern' => 'unsubscribe',
        'match_type' => 'contains',
        'is_active' => true,
    ]);

    // Match found in body
    expect($this->service->matches($pattern, 'user@example.com', 'Hello', 'Click to unsubscribe'))->toBeTrue();
    // Match found in subject
    expect($this->service->matches($pattern, 'user@example.com', 'Please unsubscribe', ''))->toBeTrue();
});

test('contains match strips HTML tags from body', function () {
    $pattern = new EmailBlockPattern([
        'pattern' => 'click here',
        'match_type' => 'contains',
        'is_active' => true,
    ]);

    expect($this->service->matches($pattern, 'user@example.com', 'Subject', '<p>Click here</p>'))->toBeTrue();
});
