<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\EmailBlockPattern\StoreEmailBlockPatternRequest;
use App\Http\Requests\EmailBlockPattern\UpdateEmailBlockPatternRequest;
use App\Http\Resources\EmailBlockPatternResource;
use App\Models\EmailBlockPattern;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class EmailBlockPatternController extends Controller
{
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', EmailBlockPattern::class);

        $patterns = EmailBlockPattern::where('organization_id', app('current_organization_id'))
            ->orderBy('created_at')
            ->get();

        return EmailBlockPatternResource::collection($patterns)->response();
    }

    public function show(EmailBlockPattern $emailBlockPattern): EmailBlockPatternResource
    {
        $this->ensureOrganizationScope($emailBlockPattern);
        $this->authorize('view', $emailBlockPattern);

        return new EmailBlockPatternResource($emailBlockPattern);
    }

    public function store(StoreEmailBlockPatternRequest $request): JsonResponse
    {
        $this->authorize('create', EmailBlockPattern::class);

        $pattern = EmailBlockPattern::create(array_merge($request->validated(), [
            'organization_id' => app('current_organization_id'),
            'created_by' => $request->user()->id,
        ]));

        return (new EmailBlockPatternResource($pattern))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateEmailBlockPatternRequest $request, EmailBlockPattern $emailBlockPattern): EmailBlockPatternResource
    {
        $this->ensureOrganizationScope($emailBlockPattern);
        $this->authorize('update', $emailBlockPattern);

        $emailBlockPattern->update($request->validated());

        return new EmailBlockPatternResource($emailBlockPattern);
    }

    public function destroy(EmailBlockPattern $emailBlockPattern): Response
    {
        $this->ensureOrganizationScope($emailBlockPattern);
        $this->authorize('delete', $emailBlockPattern);

        $emailBlockPattern->delete();

        return response()->noContent();
    }

    private function ensureOrganizationScope(EmailBlockPattern $pattern): void
    {
        if ($pattern->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
