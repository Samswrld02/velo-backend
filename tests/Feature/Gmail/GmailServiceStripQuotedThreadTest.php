<?php

use App\Services\GmailService;

test('strips the quoted thread from an html reply', function (string $body) {
    $stripped = app(GmailService::class)->stripQuotedThread($body);

    expect($stripped)->toContain('Bedankt, het werkt nu!')
        ->not->toContain('Vorige reactie')
        ->not->toContain('schreef')
        ->not->toContain('wrote:');
})->with([
    'gmail' => '<div dir="ltr">Bedankt, het werkt nu!</div><br><div class="gmail_quote gmail_quote_container"><div dir="ltr" class="gmail_attr">Op ma 1 dec 2026 om 10:00 schreef Support &lt;support@velo.nl&gt;:<br></div><blockquote class="gmail_quote"><p>Vorige reactie</p></blockquote></div>',
    'velo quote' => '<p>Bedankt, het werkt nu!</p><div class="velo-mail-quote"><p>Op Mon, 01 Dec 2026 schreef Support:</p><blockquote><p>Vorige reactie</p></blockquote></div>',
    'apple mail' => '<div>Bedankt, het werkt nu!</div><div><br><blockquote type="cite"><div>On 1 Dec 2026, at 10:00, Support wrote:</div><p>Vorige reactie</p></blockquote></div>',
    'apple mail with attribution outside the quote' => '<div>Bedankt, het werkt nu!</div><div>Op 1 dec 2026 om 10:00 heeft Support het volgende geschreven:</div><div>On 1 Dec 2026, at 10:00, Support wrote:</div><blockquote type="cite"><p>Vorige reactie</p></blockquote>',
    'thunderbird' => '<p>Bedankt, het werkt nu!</p><div class="moz-cite-prefix">Op 01-12-2026 om 10:00 schreef Support:</div><blockquote type="cite" cite="mid:abc"><p>Vorige reactie</p></blockquote>',
    'outlook web' => '<div>Bedankt, het werkt nu!</div><div id="appendonsend"></div><hr><div id="divRplyFwdMsg"><b>Van:</b> Support</div><div><p>Vorige reactie</p></div>',
    'outlook without appendonsend' => '<div>Bedankt, het werkt nu!</div><hr style="display:inline-block"><div id="divRplyFwdMsg"><b>From:</b> Support</div><div><p>Vorige reactie</p></div>',
    'outlook mobile' => '<div>Bedankt, het werkt nu!</div><div id="mail-editor-reference-message-container"><p>Vorige reactie</p></div>',
    'yahoo' => '<div>Bedankt, het werkt nu!</div><div class="yahoo_quoted"><p>Vorige reactie</p></div>',
]);

test('keeps the html document around the reply intact', function () {
    $body = '<html><head><style>p { color: red; }</style></head><body><p>Bedankt, het werkt nu!</p><div class="gmail_quote">Vorige reactie</div></body></html>';

    $stripped = app(GmailService::class)->stripQuotedThread($body);

    expect($stripped)->toContain('<style>p { color: red; }</style>')
        ->toContain('<p>Bedankt, het werkt nu!</p>')
        ->not->toContain('Vorige reactie');
});

test('strips the quoted thread from a plain text reply', function (string $body) {
    expect(app(GmailService::class)->stripQuotedThread($body))->toBe("Bedankt, het werkt nu!\n\nGroet, Jan");
})->with([
    'dutch attribution' => "Bedankt, het werkt nu!\n\nGroet, Jan\n\nOp ma 1 dec 2026 om 10:00 schreef Support <support@velo.nl>:\n> Vorige reactie",
    'english attribution' => "Bedankt, het werkt nu!\n\nGroet, Jan\n\nOn Mon, Dec 1, 2026 at 10:00 AM Support <support@velo.nl> wrote:\n> Vorige reactie",
    'only quote markers' => "Bedankt, het werkt nu!\n\nGroet, Jan\n> Vorige reactie\n> nog een regel",
    'original message separator' => "Bedankt, het werkt nu!\n\nGroet, Jan\n\n-----Original Message-----\nFrom: Support\nVorige reactie",
    'dutch original message separator' => "Bedankt, het werkt nu!\n\nGroet, Jan\n\n-----Oorspronkelijk bericht-----\nVan: Support\nVorige reactie",
]);

test('leaves a body without a quoted thread unchanged', function (string $body) {
    expect(app(GmailService::class)->stripQuotedThread($body))->toBe($body);
})->with([
    'html' => '<p>Hallo, ik heb een vraag over mijn bestelling.</p><blockquote>Een citaat dat ik zelf typ</blockquote>',
    'plain text' => "Hallo,\n\nik heb een vraag over mijn bestelling.",
    'empty' => '',
]);

test('returns the original body when stripping would leave nothing', function (string $body) {
    expect(app(GmailService::class)->stripQuotedThread($body))->toBe($body);
})->with([
    'html' => '<div class="gmail_quote"><p>Alleen de vorige reactie</p></div>',
    'plain text' => "> Alleen de vorige reactie\n> nog een regel",
]);
