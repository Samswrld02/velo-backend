<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\TicketEditorSnapshot\UpdateTicketEditorSnapshotRequest;
use App\Models\Ticket;
use App\Models\TicketEditorSnapshot;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class TicketEditorSnapshotController extends Controller
{
    /**
     * Return the current Yjs state for a given editor type (reply|note).
     */
    public function show(Ticket $ticket, string $type): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('view', $ticket);
        $this->validateEditorType($type);

        $snapshot = $ticket->editorSnapshots()
            ->where('editor_type', $type)
            ->first();

        if (! $snapshot) {
            return response()->json(['state' => null]);
        }

        return response()->json([
            'state' => base64_encode($snapshot->state),
            'updated_at' => $snapshot->updated_at?->toISOString(),
        ]);
    }

    /**
     * Persist the latest Yjs document state for a given editor type.
     */
    public function update(UpdateTicketEditorSnapshotRequest $request, Ticket $ticket, string $type): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);
        $this->validateEditorType($type);

        $snapshot = TicketEditorSnapshot::updateOrCreate(
            [
                'ticket_id' => $ticket->id,
                'editor_type' => $type,
            ],
            [
                'state' => base64_decode($request->validated('state')),
                'updated_at' => now(),
            ],
        );

        return response()->json([
            'state' => base64_encode($snapshot->state),
            'updated_at' => $snapshot->updated_at?->toISOString(),
        ]);
    }

    /**
     * Delete the snapshot when the editor content is sent/cleared.
     */
    public function destroy(Ticket $ticket, string $type): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);
        $this->validateEditorType($type);

        $ticket->editorSnapshots()
            ->where('editor_type', $type)
            ->delete();

        return response()->json(null, 204);
    }

    private function ensureOrganizationScope(Ticket $ticket): void
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }

    private function validateEditorType(string $type): void
    {
        if (! in_array($type, ['reply', 'note'], true)) {
            throw new ModelNotFoundException;
        }
    }
}
