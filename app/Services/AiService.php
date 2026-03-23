<?php

namespace App\Services;

use App\Enums\MessageVisibility;
use App\Models\Ticket;
use Illuminate\Support\Facades\Log;

class AiService
{
    public function __construct(
        private readonly ClaudeCodeService $claudeCode,
    ) {}

    /**
     * @return list<array{label: string, body: string}>
     */
    public function suggestReplies(Ticket $ticket): array
    {
        $ticket->loadMissing(['requester']);
        $ticket->setRelation(
            'messages',
            $ticket->messages()->where('visibility', MessageVisibility::Public)->get()
        );

        $locale = $ticket->requester?->locale ?? 'nl';
        $systemPrompt = $this->buildSystemPrompt($locale);
        $userPrompt = $this->buildUserPrompt($ticket);

        $safeUserPrompt = str_replace(['<system>', '</system>'], '', $userPrompt);

        $output = $this->claudeCode->ask("<system>\n{$systemPrompt}\n</system>\n\n{$safeUserPrompt}");

        return $this->parseResponse($output);
    }

    private const LOCALE_LABELS = [
        'nl' => 'Nederlands',
        'en' => 'English',
        'fr' => 'Français',
        'de' => 'Deutsch',
    ];

    private function buildSystemPrompt(string $locale): string
    {
        $language = self::LOCALE_LABELS[$locale] ?? self::LOCALE_LABELS['nl'];

        return <<<PROMPT
        Je bent een behulpzame helpdesk-assistent voor Velo Helpdesk. Je taak is om 2-3 korte, professionele antwoordsuggesties te genereren op basis van de ticketcontext.

        Regels:
        - Schrijf in het {$language}.
        - Houd elke suggestie kort en professioneel (max 3 zinnen).
        - Geef elke suggestie een kort label (max 5 woorden).
        - Reageer als een helpdeskmedewerker, niet als de klant.
        - Retourneer ALLEEN geldige JSON, geen extra tekst.

        Retourneer een JSON-array met objecten: [{"label": "...", "body": "..."}]
        PROMPT;
    }

    private function buildUserPrompt(Ticket $ticket): string
    {
        $parts = [];

        $parts[] = "Onderwerp: {$ticket->subject}";

        if ($ticket->requester) {
            $parts[] = "Aanvrager: {$ticket->requester->name}";
        }

        if ($ticket->description) {
            $parts[] = 'Beschrijving: '.mb_substr(strip_tags($ticket->description), 0, 2000);
        }

        $messages = $ticket->messages
            ->sortBy('created_at')
            ->take(10);

        if ($messages->isNotEmpty()) {
            $parts[] = "\nBerichtgeschiedenis:";

            foreach ($messages as $message) {
                $authorLabel = $message->author_type->value === 'contact' ? 'Klant' : 'Medewerker';
                $body = mb_substr(strip_tags($message->body), 0, 500);
                $parts[] = "[{$authorLabel}]: {$body}";
            }
        }

        $parts[] = "\nGenereer 2-3 antwoordsuggesties als JSON-array.";

        return implode("\n", $parts);
    }

    /**
     * @return list<array{label: string, body: string}>
     */
    private function parseResponse(string $output): array
    {
        $data = json_decode($output, true);

        if (! is_array($data)) {
            Log::warning('Claude Code gaf onverwacht antwoord (geen JSON-envelope): '.mb_substr($output, 0, 500));

            return [];
        }

        $text = $data['result'] ?? '';

        // Extract JSON from the response (may be wrapped in markdown code block)
        if (preg_match('/\[.*\]/s', $text, $matches)) {
            $text = $matches[0];
        }

        $suggestions = json_decode($text, true);

        if (! is_array($suggestions)) {
            Log::warning('Ongeldig AI-antwoordformaat: '.$text);

            return [];
        }

        return array_values(array_filter(
            array_map(function (mixed $item): ?array {
                if (! is_array($item) || ! isset($item['label'], $item['body'])) {
                    return null;
                }

                return [
                    'label' => mb_substr((string) $item['label'], 0, 100),
                    'body' => mb_substr((string) $item['body'], 0, 2000),
                ];
            }, $suggestions),
        ));
    }
}
