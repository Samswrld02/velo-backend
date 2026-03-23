<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\TicketUpdated;
use App\Http\Controllers\Controller;
use App\Http\Resources\BulkOperationResource;
use App\Models\ActivityLog;
use App\Models\BulkOperation;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class BulkOperationController extends Controller
{
    private const ACTION_LABELS = [
        'status' => 'Status wijziging',
        'priority' => 'Prioriteit wijziging',
        'assign' => 'Toewijzing',
        'unassign' => 'Toewijzing verwijderd',
        'add_tags' => 'Tags toegevoegd',
        'remove_tags' => 'Tags verwijderd',
    ];

    public function index(): AnonymousResourceCollection
    {
        $organizationId = app('current_organization_id');

        $operations = BulkOperation::where('organization_id', $organizationId)
            ->where('created_at', '>=', now()->subHours(24))
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        return BulkOperationResource::collection($operations);
    }

    public function destroy(Request $request, BulkOperation $bulkOperation): JsonResponse
    {
        $organizationId = app('current_organization_id');

        if ($bulkOperation->organization_id !== $organizationId) {
            abort(404);
        }

        if (! $bulkOperation->is_undoable) {
            return response()->json([
                'message' => 'Deze bewerking kan niet ongedaan worden gemaakt.',
            ], 422);
        }

        $user = $request->user();

        DB::transaction(function () use ($bulkOperation, $user, $organizationId) {
            $bulkOperation = BulkOperation::lockForUpdate()->find($bulkOperation->id);

            if ($bulkOperation->reverted_at !== null) {
                abort(422, 'Deze bewerking is al ongedaan gemaakt.');
            }

            if ($bulkOperation->expires_at->isPast()) {
                abort(422, 'De periode om deze bewerking ongedaan te maken is verlopen.');
            }

            $snapshot = $bulkOperation->snapshot;

            foreach ($bulkOperation->ticket_ids as $ticketId) {
                $ticket = Ticket::find($ticketId);
                if (! $ticket || $ticket->organization_id !== $organizationId) {
                    continue;
                }

                $ticketSnapshot = $snapshot[$ticketId] ?? null;
                if (! $ticketSnapshot) {
                    continue;
                }

                $this->restoreTicket($ticket, $ticketSnapshot, $bulkOperation->action);

                ActivityLog::create([
                    'organization_id' => $organizationId,
                    'inbox_id' => $ticket->inbox_id,
                    'ticket_id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'ticket_subject' => $ticket->subject,
                    'event_type' => 'bulk_operation_reverted',
                    'actor_name' => $user->name,
                    'actor_id' => $user->id,
                    'details' => [
                        'bulk_operation_id' => $bulkOperation->id,
                        'action' => self::ACTION_LABELS[$bulkOperation->action] ?? $bulkOperation->action,
                    ],
                ]);

                TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');
            }

            $bulkOperation->update([
                'reverted_at' => now(),
                'reverted_by' => $user->id,
            ]);
        });

        return response()->json([
            'message' => 'Bulkbewerking ongedaan gemaakt.',
        ]);
    }

    private function restoreTicket(Ticket $ticket, array $snapshot, string $action): void
    {
        match ($action) {
            'status' => $this->restoreStatus($ticket, $snapshot),
            'priority' => $ticket->update(['priority' => $snapshot['priority']]),
            'assign', 'unassign' => $this->restoreAssignees($ticket, $snapshot),
            'add_tags', 'remove_tags' => $ticket->update(['tags' => $snapshot['tags']]),
            default => null,
        };
    }

    private function restoreStatus(Ticket $ticket, array $snapshot): void
    {
        $ticket->update([
            'status' => $snapshot['status'],
            'resolved_at' => $snapshot['resolved_at'] ? Carbon::parse($snapshot['resolved_at']) : null,
            'closed_at' => $snapshot['closed_at'] ? Carbon::parse($snapshot['closed_at']) : null,
        ]);
    }

    private function restoreAssignees(Ticket $ticket, array $snapshot): void
    {
        TicketAssignee::where('ticket_id', $ticket->id)->delete();

        $previousAssigneeIds = $snapshot['assignee_ids'] ?? [];
        if (! empty($previousAssigneeIds)) {
            TicketAssignee::insert(array_map(fn (string $userId) => [
                'ticket_id' => $ticket->id,
                'user_id' => $userId,
            ], $previousAssigneeIds));
        }
    }
}
