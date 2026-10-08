<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\User;
use App\Services\MentionService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketMentionableUserController extends Controller
{
    /**
     * Colleagues that can be mentioned on this ticket, for the "@" dropdown.
     */
    public function __invoke(Request $request, Ticket $ticket, MentionService $mentionService): JsonResponse
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }

        $this->authorize('view', $ticket);

        $users = $mentionService->usersWhoCanBeMentioned($ticket, $request->user())
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ]);

        return response()->json($users);
    }
}
