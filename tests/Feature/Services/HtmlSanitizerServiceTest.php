<?php

use App\Services\HtmlSanitizerService;

beforeEach(function () {
    $this->sanitizer = new HtmlSanitizerService(disableCache: true);
});

test('it keeps mention spans with their user id and label', function () {
    $html = '<p>Kun jij kijken <span class="mention" data-type="mention" data-id="01a1-uuid" data-label="Jan Jansen">@Jan Jansen</span>?</p>';

    expect($this->sanitizer->sanitize($html))
        ->toBe('<p>Kun jij kijken <span class="mention" data-type="mention" data-id="01a1-uuid" data-label="Jan Jansen">@Jan Jansen</span>?</p>');
});

test('it still strips scripts and event handlers', function () {
    $html = '<p onclick="alert(1)">Hoi<script>alert(1)</script> <span data-id="x" onmouseover="alert(1)">@Jan</span></p>';

    $result = $this->sanitizer->sanitize($html);

    expect($result)->not->toContain('script')
        ->and($result)->not->toContain('onclick')
        ->and($result)->not->toContain('onmouseover')
        ->and($result)->toContain('data-id="x"');
});

test('it keeps the existing allowed markup', function () {
    $html = '<p><strong>Vet</strong> en <a href="https://velo.nl">link</a></p>';

    expect($this->sanitizer->sanitize($html))
        ->toBe('<p><strong>Vet</strong> en <a href="https://velo.nl" target="_blank" rel="noreferrer noopener">link</a></p>');
});
