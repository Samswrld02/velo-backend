<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class PostmarkService
{
    /**
     * Send an email via the Postmark API.
     *
     * @return array<string, mixed>
     */
    public function sendEmail(
        string $from,
        string $to,
        string $subject,
        string $htmlBody,
        ?string $inReplyTo = null,
    ): array {
        $payload = [
            'From' => $from,
            'To' => $to,
            'Subject' => $subject,
            'HtmlBody' => $htmlBody,
            'MessageStream' => 'outbound',
        ];

        if ($inReplyTo) {
            $payload['Headers'] = [
                ['Name' => 'In-Reply-To', 'Value' => $inReplyTo],
                ['Name' => 'References', 'Value' => $inReplyTo],
            ];
        }

        $response = Http::withHeaders([
            'X-Postmark-Server-Token' => config('services.postmark.token'),
            'Accept' => 'application/json',
        ])->post('https://api.postmarkapp.com/email', $payload);

        if (! $response->successful()) {
            throw new RuntimeException('Postmark verzending mislukt: '.$response->body());
        }

        return $response->json();
    }
}
