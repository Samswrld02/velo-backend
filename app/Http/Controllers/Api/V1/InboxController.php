<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inbox\StoreInboxRequest;
use App\Http\Requests\Inbox\UpdateInboxRequest;
use App\Http\Resources\InboxResource;
use App\Jobs\SyncGmailInboxJob;
use App\Models\Inbox;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class InboxController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Inbox::class);

        $perPage = min($request->integer('per_page', 25), 100);

        $inboxes = QueryBuilder::for(Inbox::class)
            ->allowedFilters(
                AllowedFilter::exact('is_active'),
                AllowedFilter::exact('connection_type'),
                AllowedFilter::callback('search', function ($query, $value): void {
                    $query->where(function ($q) use ($value): void {
                        $q->where('name', 'like', "%{$value}%")
                            ->orWhere('email_address', 'like', "%{$value}%");
                    });
                }),
            )
            ->allowedSorts('name', 'email_address', 'created_at')
            ->defaultSort('name')
            ->paginate($perPage)
            ->withQueryString();

        return InboxResource::collection($inboxes);
    }

    public function show(Inbox $inbox): InboxResource
    {
        $this->ensureOrganizationScope($inbox);
        $this->authorize('view', $inbox);

        $inbox->load('users');

        return new InboxResource($inbox);
    }

    public function store(StoreInboxRequest $request): JsonResponse
    {
        $this->authorize('create', Inbox::class);

        $inbox = Inbox::create([
            ...$request->validated(),
            'organization_id' => app('current_organization_id'),
        ]);

        return (new InboxResource($inbox))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateInboxRequest $request, Inbox $inbox): InboxResource
    {
        $this->ensureOrganizationScope($inbox);
        $this->authorize('update', $inbox);

        $inbox->update($request->validated());

        return new InboxResource($inbox->fresh());
    }

    public function destroy(Inbox $inbox): Response
    {
        $this->ensureOrganizationScope($inbox);
        $this->authorize('delete', $inbox);

        $inbox->delete();

        return response()->noContent();
    }

    public function syncGmail(Inbox $inbox): JsonResponse
    {
        $this->ensureOrganizationScope($inbox);
        $this->authorize('update', $inbox);

        if ($inbox->connection_type !== 'gmail') {
            return response()->json(['message' => 'Dit postvak is niet van het type Gmail.', 'code' => ErrorCode::InboxNotGmail->value], 422);
        }

        SyncGmailInboxJob::dispatch($inbox->id)->onQueue('gmail');

        return response()->json(['message' => 'Synchronisatie gestart.'], 202);
    }

    private function ensureOrganizationScope(Inbox $inbox): void
    {
        if ($inbox->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
