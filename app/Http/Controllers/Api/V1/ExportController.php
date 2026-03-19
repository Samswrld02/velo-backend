<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController extends Controller
{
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

    private function sanitizeCsvValue(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@'], true)) {
            return "\t".$str;
        }

        return $str;
    }
}
