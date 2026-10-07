<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\UsersMentionedInNotepad;
use App\Http\Controllers\Controller;
use App\Http\Requests\TicketNotepad\StoreTicketNotepadRequest;
use App\Http\Resources\TicketNotepadEntryResource;
use App\Models\Ticket;
use App\Models\TicketNotepadEntry;
use App\Models\User;
use App\Services\NotepadMentionService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TicketNotepadController extends Controller
{
    public function index(Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('view', $ticket);

        $entries = $ticket->notepadEntries()
            ->with('mentionedUsers')
            ->orderBy('order_index')
            ->get();

        return TicketNotepadEntryResource::collection($entries)->response();
    }

    public function store(StoreTicketNotepadRequest $request, Ticket $ticket, NotepadMentionService $mentionService): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        $validated = $request->validated();
        $maxOrderIndex = $ticket->notepadEntries()->max('order_index') ?? -1;

        $data = [
            'entry_type' => $validated['entry_type'],
            'content' => $validated['content'] ?? null,
            'language' => $validated['language'] ?? null,
            'order_index' => $maxOrderIndex + 1,
            'created_by' => $request->user()->id,
        ];

        if (in_array($validated['entry_type'], ['file', 'image']) && $request->hasFile('file')) {
            $file = $request->file('file');
            $path = Storage::disk('public')->putFile("notepad/{$ticket->id}", $file);
            $data['file_url'] = $path;
            $data['file_name'] = $file->getClientOriginalName();
        }

        $entry = $ticket->notepadEntries()->create($data);

        $this->syncMentions($entry, $request->user(), $mentionService);
        $entry->load('mentionedUsers');

        return (new TicketNotepadEntryResource($entry))
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, Ticket $ticket, TicketNotepadEntry $entry, NotepadMentionService $mentionService): TicketNotepadEntryResource
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        if ($entry->ticket_id !== $ticket->id) {
            throw new ModelNotFoundException;
        }

        $validated = $request->validate([
            'content' => ['sometimes', 'nullable', 'string'],
            'order_index' => ['sometimes', 'integer', 'min:0'],
            'language' => ['sometimes', 'nullable', Rule::in([
                'javascript', 'typescript', 'python', 'html',
                'css', 'json', 'sql', 'bash', 'plaintext',
            ])],
        ]);

        $entry->update($validated);

        if (array_key_exists('content', $validated)) {
            $this->syncMentions($entry, $request->user(), $mentionService);
        }

        $entry->load('mentionedUsers');

        return new TicketNotepadEntryResource($entry);
    }

    public function reorder(Request $request, Ticket $ticket): Response
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        $validated = $request->validate([
            'entries' => ['required', 'array'],
            'entries.*' => ['uuid'],
        ]);

        foreach ($validated['entries'] as $index => $entryId) {
            $ticket->notepadEntries()->where('id', $entryId)->update(['order_index' => $index]);
        }

        return response()->noContent();
    }

    public function destroy(Ticket $ticket, TicketNotepadEntry $entry): Response
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        if ($entry->ticket_id !== $ticket->id) {
            throw new ModelNotFoundException;
        }

        if ($entry->file_url) {
            Storage::disk('public')->delete($entry->file_url);
        }

        $entry->delete();

        return response()->noContent();
    }

    /**
     * Store the mentions of an entry and notify only the users that are newly mentioned.
     */
    private function syncMentions(TicketNotepadEntry $entry, User $author, NotepadMentionService $mentionService): void
    {
        $newlyMentionedUsers = $mentionService->syncMentions($entry, $author);

        if ($newlyMentionedUsers->isNotEmpty()) {
            UsersMentionedInNotepad::dispatch($entry, $author, $newlyMentionedUsers);
        }
    }

    private function ensureOrganizationScope(Ticket $ticket): void
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
