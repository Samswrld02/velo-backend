<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Enums\TicketStatus;
use App\Events\TicketUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ticket\BulkUpdateTicketRequest;
use App\Http\Requests\Ticket\MergeTicketsRequest;
use App\Jobs\ExecuteAutomationRulesJob;
use App\Models\ActivityLog;
use App\Models\BulkOperation;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\TicketMessage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class TicketBulkController extends Controller
{
    private const STATUS_LABELS = [
        'new' => 'Nieuw',
        'in_progress' => 'In behandeling',
        'on_hold' => 'In wacht',
        'waiting_for_customer' => 'Wacht op klant',
        'resolved' => 'Opgelost',
        'closed' => 'Gesloten',
    ];

    private const PRIORITY_LABELS = [
        'low' => 'Laag',
        'normal' => 'Normaal',
        'high' => 'Hoog',
        'critical' => 'Kritiek',
    ];

    public function update(BulkUpdateTicketRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $organizationId = app('current_organization_id');

        $tickets = Ticket::where('organization_id', $organizationId)
            ->whereIn('id', $validated['ticket_ids'])
            ->get();

        // Eager-load assignees for assign/unassign snapshot
        if (in_array($validated['action'], ['assign', 'unassign'])) {
            $tickets->load('assignees');
        }

        $action = $validated['action'];
        $updated = 0;
        $failed = [];
        $snapshot = [];
        $updatedTicketIds = [];

        foreach ($tickets as $ticket) {
            if (! Gate::allows('update', $ticket)) {
                $failed[] = ['id' => $ticket->id, 'reason' => 'Geen toestemming om dit ticket bij te werken.'];

                continue;
            }

            // Capture snapshot BEFORE applying changes
            $ticketSnapshot = $this->captureSnapshot($ticket, $action);

            $changed = match ($action) {
                'status' => $this->applyStatusChange($ticket, $validated['status'], $user, $organizationId),
                'priority' => $this->applyPriorityChange($ticket, $validated['priority'], $user, $organizationId),
                'assign' => $this->applyAssign($ticket, $validated['assignee_id'], $user, $organizationId),
                'unassign' => $this->applyUnassign($ticket, $user, $organizationId),
                'add_tags' => $this->applyAddTags($ticket, $validated['tags'], $user, $organizationId),
                'remove_tags' => $this->applyRemoveTags($ticket, $validated['tags'], $user, $organizationId),
                default => false,
            };

            if ($changed) {
                TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');
                $snapshot[$ticket->id] = $ticketSnapshot;
                $updatedTicketIds[] = $ticket->id;
                $updated++;
            }
        }

        $bulkOperationId = null;

        if ($updated > 0) {
            $bulkOperation = BulkOperation::create([
                'organization_id' => $organizationId,
                'actor_id' => $user->id,
                'actor_name' => $user->name,
                'operation_type' => 'bulk_update',
                'action' => $action,
                'ticket_ids' => $updatedTicketIds,
                'snapshot' => $snapshot,
                'is_undoable' => true,
                'expires_at' => now()->addHours(24),
            ]);

            $bulkOperationId = $bulkOperation->id;
        }

        return response()->json([
            'message' => "Bulk update voltooid: {$updated} van {$tickets->count()} tickets bijgewerkt.",
            'updated' => $updated,
            'total' => $tickets->count(),
            'failed' => $failed,
            'bulk_operation_id' => $bulkOperationId,
        ]);
    }

    public function merge(MergeTicketsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $organizationId = app('current_organization_id');

        $targetTicket = Ticket::findOrFail($validated['target_ticket_id']);
        $this->ensureOrganizationScope($targetTicket);
        $this->authorize('update', $targetTicket);

        $sourceTickets = Ticket::whereIn('id', $validated['source_ticket_ids'])->get();

        foreach ($sourceTickets as $source) {
            $this->ensureOrganizationScope($source);
            $this->authorize('update', $source);
        }

        DB::transaction(function () use ($sourceTickets, $targetTicket, $user, $organizationId) {
            foreach ($sourceTickets as $source) {
                // Move all messages from source to target
                TicketMessage::where('ticket_id', $source->id)
                    ->update(['ticket_id' => $targetTicket->id]);

                // Move notepad entries from source to target
                DB::table('ticket_notepad_entries')
                    ->where('ticket_id', $source->id)
                    ->update(['ticket_id' => $targetTicket->id]);

                // Move assignees (skip duplicates)
                $existingAssigneeIds = TicketAssignee::where('ticket_id', $targetTicket->id)
                    ->pluck('user_id')
                    ->toArray();

                TicketAssignee::where('ticket_id', $source->id)
                    ->whereNotIn('user_id', $existingAssigneeIds)
                    ->update(['ticket_id' => $targetTicket->id]);

                // Remove remaining duplicate assignees
                TicketAssignee::where('ticket_id', $source->id)->delete();

                // Merge tags (union of both)
                $sourceTags = $source->tags ?? [];
                $targetTags = $targetTicket->tags ?? [];
                $mergedTags = array_values(array_unique(array_merge($targetTags, $sourceTags)));
                $targetTicket->update(['tags' => $mergedTags]);

                // Log activity on source
                ActivityLog::create([
                    'organization_id' => $organizationId,
                    'inbox_id' => $source->inbox_id,
                    'ticket_id' => $source->id,
                    'ticket_number' => $source->ticket_number,
                    'ticket_subject' => $source->subject,
                    'event_type' => 'ticket_merged',
                    'actor_name' => $user->name,
                    'actor_id' => $user->id,
                    'details' => [
                        'merged_into_ticket_id' => $targetTicket->id,
                        'merged_into_ticket_number' => $targetTicket->ticket_number,
                    ],
                ]);

                // Close the source ticket
                $source->update([
                    'status' => TicketStatus::Closed->value,
                    'closed_at' => now(),
                ]);

                TicketUpdated::dispatch($source->id, $source->organization_id, 'updated');
            }

            // Add single combined system message about the merge
            $sourceDescriptions = $sourceTickets->map(fn ($s) => "#{$s->ticket_number} ({$s->subject})")->join(', ');
            TicketMessage::create([
                'ticket_id' => $targetTicket->id,
                'author_type' => MessageAuthorType::System->value,
                'author_id' => $user->id,
                'visibility' => MessageVisibility::Internal->value,
                'body' => "Tickets {$sourceDescriptions} samengevoegd met dit ticket.",
            ]);

            // Log activity on target
            $sourceNumbers = $sourceTickets->pluck('ticket_number')->map(fn ($n) => "#{$n}")->join(', ');
            ActivityLog::create([
                'organization_id' => $organizationId,
                'inbox_id' => $targetTicket->inbox_id,
                'ticket_id' => $targetTicket->id,
                'ticket_number' => $targetTicket->ticket_number,
                'ticket_subject' => $targetTicket->subject,
                'event_type' => 'tickets_merged_into',
                'actor_name' => $user->name,
                'actor_id' => $user->id,
                'details' => [
                    'source_ticket_ids' => $sourceTickets->pluck('id')->toArray(),
                    'source_ticket_numbers' => $sourceNumbers,
                ],
            ]);

            TicketUpdated::dispatch($targetTicket->id, $targetTicket->organization_id, 'updated');
        });

        $bulkOperation = BulkOperation::create([
            'organization_id' => $organizationId,
            'actor_id' => $user->id,
            'actor_name' => $user->name,
            'operation_type' => 'bulk_merge',
            'action' => 'merge',
            'ticket_ids' => array_merge([$targetTicket->id], $sourceTickets->pluck('id')->toArray()),
            'snapshot' => [],
            'is_undoable' => false,
        ]);

        return response()->json([
            'message' => "{$sourceTickets->count()} ticket(s) samengevoegd naar #{$targetTicket->ticket_number}.",
            'target_ticket_id' => $targetTicket->id,
            'merged_count' => $sourceTickets->count(),
            'bulk_operation_id' => $bulkOperation->id,
        ]);
    }

    private function applyStatusChange(Ticket $ticket, string $newStatus, $user, string $organizationId): bool
    {
        if ($ticket->status->value === $newStatus) {
            return false;
        }

        $oldStatus = $ticket->status->value;
        $timestamps = $this->statusTimestamps(TicketStatus::from($newStatus), $ticket);

        $ticket->update(array_merge(['status' => $newStatus], $timestamps));
        $ticket->refresh();

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'status_changed',
            'actor_name' => $user->name,
            'actor_id' => $user->id,
            'details' => [
                'old_value' => self::STATUS_LABELS[$oldStatus] ?? $oldStatus,
                'new_value' => self::STATUS_LABELS[$newStatus] ?? $newStatus,
            ],
        ]);

        if ($ticket->status === TicketStatus::Closed) {
            ExecuteAutomationRulesJob::dispatch($ticket->inbox_id, 'ticket_closed', $ticket->id);
        }

        if ($ticket->status === TicketStatus::OnHold) {
            ExecuteAutomationRulesJob::dispatch($ticket->inbox_id, 'ticket_on_hold', $ticket->id);
        }

        if ($ticket->status === TicketStatus::WaitingForCustomer) {
            ExecuteAutomationRulesJob::dispatch($ticket->inbox_id, 'ticket_waiting_for_customer', $ticket->id);
        }

        return true;
    }

    private function applyPriorityChange(Ticket $ticket, string $newPriority, $user, string $organizationId): bool
    {
        if ($ticket->priority->value === $newPriority) {
            return false;
        }

        $oldPriority = $ticket->priority->value;
        $ticket->update(['priority' => $newPriority]);

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'priority_changed',
            'actor_name' => $user->name,
            'actor_id' => $user->id,
            'details' => [
                'old_value' => self::PRIORITY_LABELS[$oldPriority] ?? $oldPriority,
                'new_value' => self::PRIORITY_LABELS[$newPriority] ?? $newPriority,
            ],
        ]);

        ExecuteAutomationRulesJob::dispatch($ticket->inbox_id, 'priority_changed', $ticket->id);

        return true;
    }

    private function applyAssign(Ticket $ticket, string $assigneeId, $user, string $organizationId): bool
    {
        $created = TicketAssignee::firstOrCreate([
            'ticket_id' => $ticket->id,
            'user_id' => $assigneeId,
        ]);

        if (! $created->wasRecentlyCreated) {
            return false;
        }

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'assignee_added',
            'actor_name' => $user->name,
            'actor_id' => $user->id,
            'details' => ['assignee_id' => $assigneeId],
        ]);

        return true;
    }

    private function applyUnassign(Ticket $ticket, $user, string $organizationId): bool
    {
        $deleted = TicketAssignee::where('ticket_id', $ticket->id)->delete();

        if ($deleted === 0) {
            return false;
        }

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'assignees_removed',
            'actor_name' => $user->name,
            'actor_id' => $user->id,
            'details' => [],
        ]);

        return true;
    }

    private function applyAddTags(Ticket $ticket, array $tags, $user, string $organizationId): bool
    {
        $currentTags = $ticket->tags ?? [];
        $newTags = array_values(array_unique(array_merge($currentTags, $tags)));

        if ($currentTags === $newTags) {
            return false;
        }

        $ticket->update(['tags' => $newTags]);

        $addedTags = array_diff($tags, $currentTags);
        foreach ($addedTags as $tagName) {
            ActivityLog::create([
                'organization_id' => $organizationId,
                'inbox_id' => $ticket->inbox_id,
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'ticket_subject' => $ticket->subject,
                'event_type' => 'tag_added',
                'actor_name' => $user->name,
                'actor_id' => $user->id,
                'details' => ['tag_name' => $tagName],
            ]);
        }

        return true;
    }

    private function applyRemoveTags(Ticket $ticket, array $tags, $user, string $organizationId): bool
    {
        $currentTags = $ticket->tags ?? [];
        $newTags = array_values(array_diff($currentTags, $tags));

        if ($currentTags === $newTags) {
            return false;
        }

        $ticket->update(['tags' => $newTags]);

        $removedTags = array_intersect($tags, $currentTags);
        foreach ($removedTags as $tagName) {
            ActivityLog::create([
                'organization_id' => $organizationId,
                'inbox_id' => $ticket->inbox_id,
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'ticket_subject' => $ticket->subject,
                'event_type' => 'tag_removed',
                'actor_name' => $user->name,
                'actor_id' => $user->id,
                'details' => ['tag_name' => $tagName],
            ]);
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function captureSnapshot(Ticket $ticket, string $action): array
    {
        return match ($action) {
            'status' => [
                'status' => $ticket->status->value,
                'resolved_at' => $ticket->resolved_at?->toISOString(),
                'closed_at' => $ticket->closed_at?->toISOString(),
            ],
            'priority' => [
                'priority' => $ticket->priority->value,
            ],
            'assign', 'unassign' => [
                'assignee_ids' => $ticket->assignees->pluck('id')->toArray(),
            ],
            'add_tags', 'remove_tags' => [
                'tags' => $ticket->tags ?? [],
            ],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    private function statusTimestamps(TicketStatus $newStatus, Ticket $ticket): array
    {
        return match ($newStatus) {
            TicketStatus::Resolved => ['resolved_at' => now(), 'closed_at' => null],
            TicketStatus::Closed => ['closed_at' => now()],
            TicketStatus::New,
            TicketStatus::InProgress,
            TicketStatus::OnHold,
            TicketStatus::WaitingForCustomer => ['resolved_at' => null, 'closed_at' => null],
        };
    }

    private function ensureOrganizationScope(Ticket $ticket): void
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
