<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\TicketTag\StoreTicketTagRequest;
use App\Http\Requests\TicketTag\UpdateTicketTagRequest;
use App\Http\Resources\TicketTagResource;
use App\Models\TicketTag;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class TicketTagController extends Controller
{
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', TicketTag::class);

        $tags = TicketTag::where('organization_id', app('current_organization_id'))
            ->orderBy('name')
            ->get();

        return TicketTagResource::collection($tags)->response();
    }

    public function show(TicketTag $tag): TicketTagResource
    {
        $this->ensureOrganizationScope($tag);
        $this->authorize('view', $tag);

        return new TicketTagResource($tag);
    }

    public function store(StoreTicketTagRequest $request): JsonResponse
    {
        $this->authorize('create', TicketTag::class);

        try {
            $tag = TicketTag::create(array_merge($request->validated(), [
                'organization_id' => app('current_organization_id'),
            ]));
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Er bestaat al een tag met deze naam.', 'code' => ErrorCode::TagAlreadyExists->value], 422);
        }

        return (new TicketTagResource($tag))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateTicketTagRequest $request, TicketTag $tag): TicketTagResource|JsonResponse
    {
        $this->ensureOrganizationScope($tag);
        $this->authorize('update', $tag);

        try {
            $tag->update($request->validated());
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Er bestaat al een tag met deze naam.', 'code' => ErrorCode::TagAlreadyExists->value], 422);
        }

        return new TicketTagResource($tag);
    }

    public function destroy(TicketTag $tag): Response
    {
        $this->ensureOrganizationScope($tag);
        $this->authorize('delete', $tag);

        $tag->delete();

        return response()->noContent();
    }

    private function ensureOrganizationScope(TicketTag $tag): void
    {
        if ($tag->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
