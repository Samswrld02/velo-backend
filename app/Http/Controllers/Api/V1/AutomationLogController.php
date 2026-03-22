<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AutomationExecutionLogResource;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class AutomationLogController extends Controller
{
    public function index(Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('view', $ticket);

        $logs = $ticket->automationLogs()
            ->with(['rule', 'action'])
            ->orderByDesc('executed_at')
            ->get();

        return AutomationExecutionLogResource::collection($logs)->response();
    }

    /**
     * Ensure the ticket belongs to the current organization.
     * SubstituteBindings runs before the org middleware, so the BelongsToOrganization
     * global scope is not active during route model binding. This explicit check
     * prevents cross-org ticket existence leaks (returns 404 instead of 403).
     */
    private function ensureOrganizationScope(Ticket $ticket): void
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
