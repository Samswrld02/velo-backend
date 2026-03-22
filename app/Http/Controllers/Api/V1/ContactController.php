<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Contact\StoreContactRequest;
use App\Http\Requests\Contact\UpdateContactRequest;
use App\Http\Resources\ContactResource;
use App\Models\Contact;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class ContactController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Contact::class);

        $perPage = min($request->integer('per_page', 25), 100);

        $contacts = QueryBuilder::for(Contact::class)
            ->allowedFilters(
                AllowedFilter::exact('is_flagged'),
                AllowedFilter::callback('search', function ($query, $value): void {
                    $query->where(function ($q) use ($value): void {
                        $q->where('name', 'like', "%{$value}%")
                            ->orWhere('email', 'like', "%{$value}%")
                            ->orWhere('company_name', 'like', "%{$value}%");
                    });
                }),
            )
            ->allowedSorts('name', 'email', 'company_name', 'created_at', 'updated_at')
            ->defaultSort('name')
            ->paginate($perPage)
            ->withQueryString();

        return ContactResource::collection($contacts);
    }

    public function show(Contact $contact): ContactResource
    {
        $this->ensureOrganizationScope($contact);
        $this->authorize('view', $contact);

        return new ContactResource($contact);
    }

    public function store(StoreContactRequest $request): JsonResponse
    {
        $this->authorize('create', Contact::class);

        $contact = Contact::create([
            ...$request->validated(),
            'organization_id' => app('current_organization_id'),
        ]);

        return (new ContactResource($contact))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateContactRequest $request, Contact $contact): ContactResource
    {
        $this->ensureOrganizationScope($contact);
        $this->authorize('update', $contact);

        $contact->update($request->validated());

        return new ContactResource($contact->fresh());
    }

    public function destroy(Contact $contact): Response
    {
        $this->ensureOrganizationScope($contact);
        $this->authorize('delete', $contact);

        $contact->delete();

        return response()->noContent();
    }

    public function restore(string $id): ContactResource|JsonResponse
    {
        $contact = Contact::withTrashed()->findOrFail($id);
        $this->ensureOrganizationScope($contact);
        $this->authorize('restore', $contact);

        if (! $contact->trashed()) {
            return response()->json([
                'message' => 'Dit contact is niet verwijderd.',
            ], 422);
        }

        $contact->restore();

        return new ContactResource($contact);
    }

    /**
     * Ensure the contact belongs to the current organization.
     * SubstituteBindings runs before the org middleware, so the BelongsToOrganization
     * global scope is not active during route model binding. This explicit check
     * prevents cross-org data leaks (returns 404 instead of 403).
     */
    private function ensureOrganizationScope(Contact $contact): void
    {
        if ($contact->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
