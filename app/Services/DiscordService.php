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
     * Redis list the Velo Discord bot reads; it switches on the payload's type.
     */
    public const BOT_EVENTS_LIST = 'discord:events';

    /**
     * @var array<string, array{emoji: string, title: string, color: int}>
     */
    private const EVENT_CONFIG = [
        'ticket_created' => ['emoji' => '🎫', 'title' => 'Nieuw ticket',                       'color' => 0x00D26A],
        'ticket_deleted' => ['emoji' => '🗑️', 'title' => 'Ticket verwijderd',                  'color' => 0xE74C3C],
        'ticket_restored' => ['emoji' => '♻️', 'title' => 'Ticket hersteld',                    'color' => 0x2ECC71],
        'ticket_merged' => ['emoji' => '🔀', 'title' => 'Ticket samengevoegd',                'color' => 0x9B59B6],
        'tickets_merged_into' => ['emoji' => '🧲', 'title' => 'Tickets samengevoegd in dit ticket', 'color' => 0x9B59B6],
        'customer_replied' => ['emoji' => '💬', 'title' => 'Klant heeft gereageerd',             'color' => 0x5865F2],
        'status_changed' => ['emoji' => '🔄', 'title' => 'Status gewijzigd',                   'color' => 0xFFA500],
        'priority_changed' => ['emoji' => '⚡', 'title' => 'Prioriteit gewijzigd',               'color' => 0xFEE75C],
        'assignee_added' => ['emoji' => '👤', 'title' => 'Medewerker toegevoegd',              'color' => 0x00CED1],
        'assignee_removed' => ['emoji' => '🚪', 'title' => 'Medewerker verwijderd',              'color' => 0x747F8D],
        'assignees_removed' => ['emoji' => '🚪', 'title' => 'Medewerkers verwijderd',             'color' => 0x747F8D],
        'tag_added' => ['emoji' => '🏷️', 'title' => 'Tag toegevoegd',                    'color' => 0x9B59B6],
        'tag_removed' => ['emoji' => '🗑️', 'title' => 'Tag verwijderd',                     'color' => 0x747F8D],
        'reply_sent' => ['emoji' => '📤', 'title' => 'Reactie verzonden',                  'color' => 0x2ECC71],
        'note_added' => ['emoji' => '📝', 'title' => 'Notitie toegevoegd',                 'color' => 0x3498DB],
        'classification_overridden' => ['emoji' => '✏️', 'title' => 'AI-classificatie overschreven',     'color' => 0xFEE75C],
        'bulk_operation_reverted' => ['emoji' => '⏪', 'title' => 'Bulk-actie teruggedraaid',           'color' => 0x747F8D],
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
        $contactEmail = $ticket->requester?->email ?? '';
        $priorityValue = $ticket->priority?->value ?? 'normal';
        $priority = self::PRIORITY_LABELS[$priorityValue] ?? 'Normaal';
        $priorityEmoji = match ($priorityValue) {
            'critical' => '🔴',
            'high' => '🟠',
            'normal' => '🟡',
            default => '🟢',
        };
        $ticketUrl = $this->getTicketUrl($ticket->id);

        return [
            'embeds' => [
                [
                    'author' => [
                        'name' => "Velo Helpdesk · {$inbox->name}",
                    ],
                    'title' => "🎫  Ticket #{$ticket->ticket_number}",
                    'url' => $ticketUrl,
                    'description' => "### {$ticket->subject}",
                    'color' => $this->hexToDecimal($brandColor),
                    'fields' => [
                        ['name' => '👤  Van',       'value' => $contactEmail ? "{$contactName}\n`{$contactEmail}`" : $contactName, 'inline' => true],
                        ['name' => "{$priorityEmoji}  Prioriteit", 'value' => $priority, 'inline' => true],
                        ['name' => '📥  Inbox',     'value' => $inbox->name, 'inline' => true],
                    ],
                    'footer' => ['text' => 'Velo Helpdesk'],
                    'timestamp' => now()->toISOString(),
                ],
            ],
            'components' => [
                [
                    'type' => 1,
                    'components' => [
                        [
                            'type' => 2,
                            'style' => 5,
                            'label' => '📂  Open Ticket',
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
        $config = self::EVENT_CONFIG[$eventType] ?? ['emoji' => '📌', 'title' => $eventType, 'color' => 0x747F8D];
        $description = $this->buildEventDescription($eventType, $details, $ticket);
        $ticketUrl = $this->getTicketUrl($ticket->id);

        $isCriticalTag = $eventType === 'tag_added' && ($details['tagName'] ?? '') === 'Kritieke fout';
        $isCriticalPriority = $eventType === 'priority_changed' && ($details['newPriority'] ?? '') === 'critical';
        $isCritical = $isCriticalTag || $isCriticalPriority;

        $embedColor = $isCritical ? 0xFF0000 : ($config['color'] ?? 0x747F8D);

        $payload = [
            'embeds' => [
                [
                    'author' => [
                        'name' => "Velo Helpdesk · {$inbox->name}",
                    ],
                    'title' => "{$config['emoji']} {$config['title']}",
                    'url' => $ticketUrl,
                    'description' => "**#{$ticket->ticket_number} — {$ticket->subject}**\n\n{$description}",
                    'color' => $embedColor,
                    'fields' => [
                        ['name' => '👤  Door', 'value' => $actorName ?: '-', 'inline' => true],
                        ['name' => '📥  Inbox', 'value' => $inbox->name, 'inline' => true],
                    ],
                    'footer' => ['text' => 'Velo Helpdesk'],
                    'timestamp' => now()->toISOString(),
                ],
            ],
            'components' => [
                [
                    'type' => 1,
                    'components' => [
                        [
                            'type' => 2,
                            'style' => 5,
                            'label' => '📂  Open Ticket',
                            'url' => $ticketUrl,
                        ],
                    ],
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
            'ticket_deleted' => sprintf('Ticket verwijderd door: **%s**', $details['actorName'] ?? '-'),
            'ticket_restored' => sprintf('Ticket hersteld door: **%s**', $details['actorName'] ?? '-'),
            'ticket_merged' => sprintf('Samengevoegd met ticket **#%s**', $details['targetTicketNumber'] ?? '-'),
            'tickets_merged_into' => sprintf(
                '%d ticket(s) samengevoegd in dit ticket',
                $details['mergedCount'] ?? 0,
            ),
            'customer_replied' => sprintf('Reactie ontvangen van: **%s**', $details['senderName'] ?? '-'),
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
            'assignee_removed', 'assignees_removed' => sprintf('Medewerker(s) verwijderd: **%s**', $details['assigneeName'] ?? '-'),
            'tag_added' => sprintf('Tag toegevoegd: **%s**', $details['tagName'] ?? '-'),
            'tag_removed' => sprintf('Tag verwijderd: **%s**', $details['tagName'] ?? '-'),
            'reply_sent' => sprintf('Reactie verzonden naar: **%s**', $details['recipientName'] ?? $details['recipientEmail'] ?? '-'),
            'note_added' => 'Interne notitie toegevoegd.',
            'classification_overridden' => sprintf(
                'AI-velden handmatig gewijzigd: **%s**',
                implode(', ', (array) ($details['fields'] ?? [])),
            ),
            'bulk_operation_reverted' => 'Bulk-actie teruggedraaid.',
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
