<?php

use App\Services\GmailService;
use Illuminate\Support\Facades\Http;

function sentGmailSubjectLine(string $subject): string
{
    Http::fake(['*' => Http::response(['id' => 'sent-id', 'threadId' => 'thread-id'])]);

    app(GmailService::class)->sendEmail('token', 'support@test.com', 'jan@example.com', $subject, '<p>Hallo</p>');

    $mime = base64_decode(strtr(Http::recorded()->first()[0]->data()['raw'], '-_', '+/'));
    $headers = explode("\r\n\r\n", $mime, 2)[0];

    preg_match('/^Subject: ([^\r\n]*(?:\r\n[ \t][^\r\n]*)*)/m', $headers, $matches);

    return $matches[1];
}

it('sends a plain subject unchanged', function (): void {
    expect(sentGmailSubjectLine('Vraag over je website'))->toBe('Vraag over je website');
});

it('encodes special characters in the subject so mail clients show them correctly', function (): void {
    $subject = 'Offerte café € 500 — reünie van de hele afdeling in het nieuwe jaar 🎉';

    $line = sentGmailSubjectLine($subject);

    expect(mb_check_encoding($line, 'ASCII'))->toBeTrue()
        ->and(iconv_mime_decode($line, 0, 'UTF-8'))->toBe($subject);
});

it('keeps a line break in the subject from adding extra mail headers', function (): void {
    expect(sentGmailSubjectLine("Hallo\r\nBcc: iemand@example.com"))->toBe('Hallo Bcc: iemand@example.com');
});
