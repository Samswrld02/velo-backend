<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Trello\StoreTrelloCommandRequest;
use App\Http\Requests\Trello\UpdateTrelloCommandRequest;
use App\Http\Resources\TrelloCommandResource;
use App\Models\Contact;
use App\Models\TrelloEmailCommand;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TrelloCommandController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $orgId = app('current_organization_id');

        $query = TrelloEmailCommand::whereHas('contact', function ($q) use ($orgId): void {
            $q->withoutGlobalScopes()->where('organization_id', $orgId);
        });

        if ($request->has('filter.contact_id')) {
            $contactId = $request->input('filter.contact_id');
            $contactExists = Contact::withoutGlobalScopes()
                ->where('id', $contactId)
                ->where('organization_id', $orgId)
                ->exists();

            if (! $contactExists) {
                return response()->json(['message' => 'Het opgegeven contact behoort niet tot deze organisatie.'], 422);
            }

            $query->where('contact_id', $contactId);
        }

        $commands = $query->with('contact')->get();

        return response()->json(TrelloCommandResource::collection($commands));
    }

    public function show(TrelloEmailCommand $trelloCommand): TrelloCommandResource
    {
        $this->ensureOrganizationScope($trelloCommand);

        $trelloCommand->load('contact');

        return new TrelloCommandResource($trelloCommand);
    }

    public function store(StoreTrelloCommandRequest $request): JsonResponse
    {
        $orgId = app('current_organization_id');

        $contactExists = Contact::withoutGlobalScopes()
            ->where('id', $request->validated('contact_id'))
            ->where('organization_id', $orgId)
            ->exists();

        if (! $contactExists) {
            return response()->json(['message' => 'Het opgegeven contact behoort niet tot deze organisatie.'], 422);
        }

        $command = TrelloEmailCommand::create([
            ...$request->validated(),
            'created_by' => $request->user()->id,
        ]);

        $command->load('contact');

        return (new TrelloCommandResource($command))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateTrelloCommandRequest $request, TrelloEmailCommand $trelloCommand): TrelloCommandResource
    {
        $this->ensureOrganizationScope($trelloCommand);

        $trelloCommand->update($request->validated());

        $trelloCommand->load('contact');

        return new TrelloCommandResource($trelloCommand);
    }

    public function destroy(TrelloEmailCommand $trelloCommand): Response
    {
        $this->ensureOrganizationScope($trelloCommand);

        $trelloCommand->delete();

        return response()->noContent();
    }

    private function ensureOrganizationScope(TrelloEmailCommand $command): void
    {
        $orgId = $command->contact()
            ->withoutGlobalScopes()
            ->value('organization_id');

        if ($orgId !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
