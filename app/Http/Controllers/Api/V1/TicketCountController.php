<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Http\Controllers\Controller;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Counts for the view tabs on the ticket list, in one request.
 *
 * "Open" means every status except resolved and closed, for every count here,
 * so the numbers on all tabs mean the same thing. Scoping follows the ticket
 * index: the organization global scope plus the viewAny policy.
 */
class TicketCountController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Ticket::class);

        $userId = $request->user()->id;

        $open = fn (): Builder => Ticket::query()->whereNotIn('status', [
            TicketStatus::Resolved->value,
            TicketStatus::Closed->value,
        ]);

        $byInbox = $open()
            ->selectRaw('inbox_id, COUNT(*) as aggregate')
            ->groupBy('inbox_id')
            ->pluck('aggregate', 'inbox_id')
            ->map(fn (int|string $count): int => (int) $count);

        return response()->json([
            'data' => [
                'open' => $open()->count(),
                'mine' => $open()->whereHas('assignees', fn (Builder $query): Builder => $query->where('users.id', $userId))->count(),
                'unassigned' => $open()->whereDoesntHave('assignees')->count(),
                'urgent' => $open()->whereIn('priority', [
                    TicketPriority::High->value,
                    TicketPriority::Critical->value,
                ])->count(),
                'by_inbox' => (object) $byInbox->all(),
            ],
        ]);
    }
}
