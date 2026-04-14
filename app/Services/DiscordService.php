<?php

namespace App\Services;

use App\Models\Inbox;
use App\Models\Organization;
use App\Models\Ticket;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DiscordService
{
    /**
     * @var array<string, array{emoji: string, title: string}>
     */
    private const EVENT_CONFIG = [
        'ticket_created' => ['emoji' => '🎫', 'title' => 'Nieuw ticket aangemaakt'],
        'status_changed' => ['emoji' => '🔄', 'title' => 'Status gewijzigd'],
        'priority_changed' => ['emoji' => '⚡', 'title' => 'Prioriteit gewijzigd'],
        'assignee_added' => ['emoji' => '👤', 'title' => 'Medewerker toegevoegd'],
        'assignee_removed' => ['emoji' => '👤', 'title' => 'Medewerker verwijderd'],
        'tag_added' => ['emoji' => '🏷️', 'title' => 'Tag toegevoegd'],
        'tag_removed' => ['emoji' => '🏷️', 'title' => 'Tag verwijderd'],
        'reply_sent' => ['emoji' => '💬', 'title' => 'Reactie verzonden'],
        'contact_changed' => ['emoji' => '📇', 'title' => 'Contact gewijzigd'],
        'trello_board_connected' => ['emoji' => '📋', 'title' => 'Trello board gekoppeld'],
        'trello_board_disconnected' => ['emoji' => '🔗', 'title' => 'Trello board ontkoppeld'],
        'trello_card_created' => ['emoji' => '🃏', 'title' => 'Trello kaart aangemaakt'],
    ];

    /**
     * @var array<string, string>
     */
    private const PRIORITY_LABELS = [
        'low' => 'Laag',
        'normal' => 'Normaal',
        'high' => 'Hoog',
        'critical' => 'Kritiek',
    ];

    /**
     * @var array<string, string>
     */
    private const STATUS_LABELS = [
        'new' => 'Nieuw',
        'in_progress' => 'In behandeling',
        'on_hold' => 'In wacht',
        'waiting_for_customer' => 'Wacht op klant',
        'resolved' => 'Opgelost',
        'closed' => 'Gesloten',
    ];

    public function sendNewTicketNotification(Inbox $inbox, Ticket $ticket, Organization $organization): void
    {
        if (! $inbox->discord_webhook_url) {
            return;
        }

        $payload = $this->buildNewTicketPayload($inbox, $ticket, $organization);
        $this->sendWebhook($inbox->discord_webhook_url, $payload);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function sendActivityLog(
        Inbox $inbox,
        Ticket $ticket,
        Organization $organization,
        string $eventType,
        string $actorName,
        array $details,
    ): void {
        if (! $inbox->discord_log_webhook_url) {
            return;
        }

        $payload = $this->buildActivityLogPayload($inbox, $ticket, $organization, $eventType, $actorName, $details);
        $this->sendWebhook($inbox->discord_log_webhook_url, $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildNewTicketPayload(Inbox $inbox, Ticket $ticket, Organization $organization): array
    {
        $brandColor = $organization->brand_colors['primary'] ?? '#4acd81';
        $contactName = $ticket->requester?->name ?? 'Onbekend';
        $priority = self::PRIORITY_LABELS[$ticket->priority?->value ?? 'normal'] ?? 'Normaal';
        $ticketUrl = $this->getTicketUrl($ticket->id);

        return [
            'embeds' => [
                [
                    'title' => '🎫 Nieuw support bericht',
                    'description' => "**#{$ticket->ticket_number} — {$ticket->subject}**",
                    'color' => $this->hexToDecimal($brandColor),
                    'fields' => [
                        ['name' => 'Van', 'value' => $contactName, 'inline' => true],
                        ['name' => 'Prioriteit', 'value' => $priority, 'inline' => true],
                        ['name' => 'Inbox', 'value' => $inbox->name, 'inline' => true],
                    ],
                    'footer' => ['text' => now()->format('d-m-Y H:i')],
                    'url' => $ticketUrl,
                ],
            ],
            'components' => [
                [
                    'type' => 1,
                    'components' => [
                        [
                            'type' => 2,
                            'style' => 5,
                            'label' => 'Open Ticket',
                            'url' => $ticketUrl,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function buildActivityLogPayload(
        Inbox $inbox,
        Ticket $ticket,
        Organization $organization,
        string $eventType,
        string $actorName,
        array $details,
    ): array {
        $config = self::EVENT_CONFIG[$eventType] ?? ['emoji' => '📌', 'title' => $eventType];
        $brandColor = $organization->brand_colors['primary'] ?? '#4acd81';
        $description = $this->buildEventDescription($eventType, $details, $ticket);
        $ticketUrl = $this->getTicketUrl($ticket->id);

        $isCriticalTag = $eventType === 'tag_added' && ($details['tagName'] ?? '') === 'Kritieke fout';
        $isCriticalPriority = $eventType === 'priority_changed' && ($details['newPriority'] ?? '') === 'critical';
        $isCritical = $isCriticalTag || $isCriticalPriority;

        $embedColor = $isCritical ? 16711680 : $this->hexToDecimal($brandColor);

        $payload = [
            'embeds' => [
                [
                    'title' => "{$config['emoji']} {$config['title']}",
                    'description' => "**#{$ticket->ticket_number} — {$ticket->subject}**\n\n{$description}",
                    'color' => $embedColor,
                    'fields' => [
                        ['name' => 'Door', 'value' => $actorName ?: '-', 'inline' => true],
                        ['name' => 'Inbox', 'value' => $inbox->name, 'inline' => true],
                    ],
                    'footer' => ['text' => now()->format('d-m-Y H:i')],
                    'url' => $ticketUrl,
                ],
            ],
        ];

        if ($isCritical) {
            $urgentMessage = $isCriticalTag
                ? '🚨 **URGENT: Kritieke fout gemeld!**'
                : '🚨 **URGENT: Prioriteit naar kritiek!**';

            if ($organization->discord_critical_role_id) {
                $urgentMessage .= " <@&{$organization->discord_critical_role_id}>";
            }

            $payload['content'] = $urgentMessage;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function buildEventDescription(string $eventType, array $details, Ticket $ticket): string
    {
        return match ($eventType) {
            'ticket_created' => sprintf(
                "Nieuw ticket aangemaakt door: **%s**\nPrioriteit: **%s**",
                $details['contactName'] ?? $ticket->requester?->name ?? 'Onbekend',
                self::PRIORITY_LABELS[$details['priority'] ?? $ticket->priority?->value ?? 'normal'] ?? 'Normaal',
            ),
            'status_changed' => sprintf(
                'Status: **%s** → **%s**',
                self::STATUS_LABELS[$details['oldStatus'] ?? ''] ?? ($details['oldStatus'] ?? '-'),
                self::STATUS_LABELS[$details['newStatus'] ?? ''] ?? ($details['newStatus'] ?? '-'),
            ),
            'priority_changed' => sprintf(
                'Prioriteit: **%s** → **%s**',
                self::PRIORITY_LABELS[$details['oldPriority'] ?? ''] ?? ($details['oldPriority'] ?? '-'),
                self::PRIORITY_LABELS[$details['newPriority'] ?? ''] ?? ($details['newPriority'] ?? '-'),
            ),
            'assignee_added' => sprintf('Medewerker toegevoegd: **%s**', $details['assigneeName'] ?? '-'),
            'assignee_removed' => sprintf('Medewerker verwijderd: **%s**', $details['assigneeName'] ?? '-'),
            'tag_added' => sprintf('Tag toegevoegd: **%s**', $details['tagName'] ?? '-'),
            'tag_removed' => sprintf('Tag verwijderd: **%s**', $details['tagName'] ?? '-'),
            'reply_sent' => sprintf('Reactie verzonden naar: **%s**', $details['recipientName'] ?? '-'),
            'contact_changed' => sprintf('Contact gewijzigd naar: **%s**', $details['newContactName'] ?? '-'),
            'trello_board_connected' => sprintf('Trello board gekoppeld: **%s**', $details['boardName'] ?? '-'),
            'trello_board_disconnected' => sprintf('Trello board ontkoppeld: **%s**', $details['boardName'] ?? '-'),
            'trello_card_created' => sprintf(
                "Kaart aangemaakt: **%s**\nIn lijst: **%s**",
                $details['cardTitle'] ?? '-',
                $details['listName'] ?? '-',
            ),
            default => $eventType,
        };
    }

    private function getTicketUrl(string $ticketId): string
    {
        return config('app.frontend_url').'/tickets/'.$ticketId;
    }

    private function hexToDecimal(string $hex): int
    {
        return (int) hexdec(ltrim($hex, '#'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendWebhook(string $url, array $payload): void
    {
        try {
            $response = Http::post($url, $payload);

            if (! $response->successful()) {
                Log::warning('Discord webhook returned non-2xx response', [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 200),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Discord webhook failed: '.$e->getMessage(), [
                'url' => $url,
            ]);
        }
    }
}
