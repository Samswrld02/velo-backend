<?php

use App\Models\EmailBlockPattern;
use App\Services\EmailBlockPatternService;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->service = new EmailBlockPatternService;
});

test('invalid regex returns false without crashing', function () {
    Log::spy();

    $pattern = new EmailBlockPattern([
        'pattern' => '[invalid regex',
        'match_type' => 'regex',
        'is_active' => true,
    ]);

    expect($this->service->matches($pattern, 'test@example.com', 'Subject', 'Body'))->toBeFalse();
});

test('invalid regex logs a warning', function () {
    Log::spy();

    $pattern = new EmailBlockPattern([
        'pattern' => '[invalid regex',
        'match_type' => 'regex',
        'is_active' => true,
    ]);

    expect($this->service->matches($pattern, 'test@example.com', 'Subject', 'Body'))->toBeFalse();

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('EmailBlockPattern regex execution error', Mockery::on(
            fn (array $ctx): bool => $ctx['pattern'] === '[invalid regex'
        ));
});

test('catastrophically backtracking regex is handled gracefully', function () {
    Log::spy();

    $originalLimit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '1000');

    try {
        $pattern = new EmailBlockPattern([
            'pattern' => '^(a+)+$',
            'match_type' => 'regex',
            'is_active' => true,
        ]);

        $result = $this->service->matches($pattern, str_repeat('a', 50).'!', '', '');

        expect($result)->toBeFalse();
        Log::shouldHaveReceived('warning')->once();
    } finally {
        ini_set('pcre.backtrack_limit', (string) $originalLimit);
    }
});
