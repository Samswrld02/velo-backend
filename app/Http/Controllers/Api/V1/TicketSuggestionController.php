<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Services\AiService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class TicketSuggestionController extends Controller
{
    public function __construct(
        private readonly AiService $aiService,
    ) {}

    public function __invoke(Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('view', $ticket);

        try {
            $suggestions = $this->aiService->suggestReplies($ticket);
        } catch (\RuntimeException $e) {
            return response()->json(['suggestions' => [], 'error' => $e->getMessage()], 200);
        }

        return response()->json(['suggestions' => $suggestions]);
    }

    private function ensureOrganizationScope(Ticket $ticket): void
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
