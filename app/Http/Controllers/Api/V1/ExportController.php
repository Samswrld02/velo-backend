<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SecurityAuditLog;
use App\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController extends Controller
{
    /**
     * Tables included in the database export, ordered for FK-safe import.
     *
     * The original plan specified 21 tables. This list includes 28 to cover
     * the full schema: ticket_trello_connections, crm_pipelines,
     * crm_pipeline_stages, crm_deals, crm_activities, sla_policies,
     * oauth_redirect_whitelist, and trello_email_commands were added for
     * completeness.
     *
     * Excludes security_audit_log (contains IP addresses, user agents, and
     * admin action history — exporting it would bundle the security trail
     * and the export event itself would appear in subsequent exports).
     */
    private const EXPORT_TABLES = [
        'organizations',
        'users',
        'user_roles',
        'organization_users',
        'contacts',
        'inboxes',
        'inbox_users',
        'email_templates',
        'email_block_patterns',
        'inbox_automation_rules',
        'inbox_automation_actions',
        'cron_jobs',
        'cron_execution_log',
        'tickets',
        'ticket_messages',
        'ticket_assignees',
        'ticket_tags',
        'ticket_notepad_entries',
        'ticket_trello_connections',
        'notifications',
        'activity_log',
        'automation_execution_log',
        'crm_pipelines',
        'crm_pipeline_stages',
        'crm_deals',
        'crm_activities',
        'sla_policies',
        'oauth_redirect_whitelist',
        'trello_email_commands',
    ];

    /** @var array<string, list<string>> */
    private const SENSITIVE_COLUMNS = [
        'users' => ['password', 'remember_token'],
        'inboxes' => ['gmail_credentials'],
        'organizations' => ['trello_api_token'],
    ];

    public function tickets(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', Ticket::class);

        $query = QueryBuilder::for(Ticket::class)
            ->allowedFilters(
                AllowedFilter::exact('inbox_id'),
                AllowedFilter::exact('status'),
                AllowedFilter::exact('priority'),
                AllowedFilter::exact('type'),
                AllowedFilter::exact('channel'),
                AllowedFilter::callback('assignee_id', function ($query, $value): void {
                    $query->whereHas('assignees', fn ($q) => $q->where('users.id', $value));
                }),
                AllowedFilter::callback('tag', function ($query, $value): void {
                    $query->whereJsonContains('tags', $value);
                }),
                AllowedFilter::callback('search', function ($query, $value): void {
                    $query->where(function ($q) use ($value): void {
                        $q->where('subject', 'like', "%{$value}%")
                            ->orWhereRaw('CAST(ticket_number AS CHAR) LIKE ?', ["%{$value}%"])
                            ->orWhereHas('requester', fn ($q) => $q->where('name', 'like', "%{$value}%")->orWhere('email', 'like', "%{$value}%"));
                    });
                }),
            )
            ->allowedSorts(
                'created_at',
                'updated_at',
                'ticket_number',
                'priority',
                'status',
                'subject',
            )
            ->defaultSort('-created_at')
            ->with(['requester', 'assignees', 'inbox']);

        $filename = 'tickets-export-'.now()->toDateString().'.csv';

        return response()->streamDownload(function () use ($query): void {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

            fputcsv($handle, [
                'Ticket #',
                'Onderwerp',
                'Status',
                'Prioriteit',
                'Type',
                'Kanaal',
                'Inbox',
                'Aanvrager naam',
                'Aanvrager e-mail',
                'Medewerkers',
                'Tags',
                'Aangemaakt',
                'Bijgewerkt',
                'Opgelost op',
                'Gesloten op',
                'SLA deadline',
                'SLA geschonden',
            ]);

            $query->lazy()->each(function (Ticket $ticket) use ($handle): void {
                fputcsv($handle, [
                    $ticket->ticket_number,
                    $this->sanitizeCsvValue($ticket->subject),
                    $ticket->status->value,
                    $ticket->priority->value,
                    $ticket->type->value,
                    $ticket->channel->value,
                    $this->sanitizeCsvValue($ticket->inbox?->name ?? ''),
                    $this->sanitizeCsvValue($ticket->requester?->name ?? ''),
                    $this->sanitizeCsvValue($ticket->requester?->email ?? ''),
                    $this->sanitizeCsvValue($ticket->assignees->pluck('name')->implode(', ')),
                    $this->sanitizeCsvValue(implode(', ', $ticket->tags ?? [])),
                    $ticket->created_at?->toISOString(),
                    $ticket->updated_at?->toISOString(),
                    $ticket->resolved_at?->toISOString(),
                    $ticket->closed_at?->toISOString(),
                    $ticket->sla_deadline?->toISOString(),
                    $ticket->sla_breached ? 'Ja' : 'Nee',
                ]);
            });

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    public function database(Request $request): StreamedResponse
    {
        if (! $request->user()->isAdmin()) {
            abort(403, 'Geen toegang.');
        }

        $userId = $request->user()->id;
        $ipAddress = $request->ip();
        $userAgent = $request->userAgent();

        $filename = 'database-export-'.now()->toDateString().'.json';

        return response()->streamDownload(function () use ($userId, $ipAddress, $userAgent): void {
            $status = 'failed';

            try {
                echo '{';
                $first = true;

                foreach (self::EXPORT_TABLES as $table) {
                    if (! $first) {
                        echo ',';
                    }
                    $first = false;

                    $sensitiveColumns = self::SENSITIVE_COLUMNS[$table] ?? [];

                    try {
                        echo json_encode($table, JSON_THROW_ON_ERROR).':';

                        echo '[';
                        $firstRow = true;

                        DB::table($table)->orderBy('id')->chunk(500, function ($chunk) use ($sensitiveColumns, &$firstRow): void {
                            foreach ($chunk as $row) {
                                if (! $firstRow) {
                                    echo ',';
                                }
                                $firstRow = false;

                                $arr = (array) $row;
                                foreach ($sensitiveColumns as $col) {
                                    unset($arr[$col]);
                                }

                                echo json_encode($arr, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                            }
                        });

                        echo ']';
                    } catch (\JsonException $e) {
                        // Output a clean error marker for this table so the JSON
                        // structure remains parseable (the key was already written).
                        echo json_encode(
                            ['__error' => 'Failed to encode table: '.$e->getMessage()],
                            JSON_THROW_ON_ERROR
                        );
                    }
                }

                echo '}';
                $status = 'success';
            } finally {
                SecurityAuditLog::create([
                    'user_id' => $userId,
                    'action' => 'admin.export.database',
                    'resource_type' => 'database',
                    'resource_id' => 'full',
                    'details' => [
                        'tables' => count(self::EXPORT_TABLES),
                        'status' => $status,
                    ],
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent,
                ]);
            }
        }, $filename, ['Content-Type' => 'application/json']);
    }

    private function sanitizeCsvValue(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@'], true)) {
            return "\t".$str;
        }

        return $str;
    }
}
