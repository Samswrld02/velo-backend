<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\EmailTemplate\StoreEmailTemplateRequest;
use App\Http\Requests\EmailTemplate\UpdateEmailTemplateRequest;
use App\Http\Resources\EmailTemplateResource;
use App\Models\EmailTemplate;
use App\Models\Organization;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class EmailTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', EmailTemplate::class);

        $templates = EmailTemplate::withoutGlobalScopes()
            ->where(function ($query): void {
                $query->where('organization_id', app('current_organization_id'))
                    ->orWhereNull('organization_id');
            })
            ->orderBy('name')
            ->get();

        return EmailTemplateResource::collection($templates)->response();
    }

    public function show(EmailTemplate $emailTemplate): EmailTemplateResource
    {
        $this->ensureOrganizationScope($emailTemplate);
        $this->authorize('view', $emailTemplate);

        return new EmailTemplateResource($emailTemplate);
    }

    public function store(StoreEmailTemplateRequest $request): JsonResponse
    {
        $this->authorize('create', EmailTemplate::class);

        $template = EmailTemplate::create(array_merge($request->validated(), [
            'organization_id' => app('current_organization_id'),
        ]));

        return (new EmailTemplateResource($template))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateEmailTemplateRequest $request, EmailTemplate $emailTemplate): EmailTemplateResource
    {
        $this->ensureOrganizationScope($emailTemplate);
        $this->authorize('update', $emailTemplate);

        $emailTemplate->update($request->validated());

        return new EmailTemplateResource($emailTemplate);
    }

    public function destroy(EmailTemplate $emailTemplate): Response
    {
        $this->ensureOrganizationScope($emailTemplate);
        $this->authorize('delete', $emailTemplate);

        Organization::where('default_email_template_id', $emailTemplate->id)
            ->update(['default_email_template_id' => null]);

        $emailTemplate->delete();

        return response()->noContent();
    }

    /**
     * Allow global templates (null organization_id) through; reject cross-org templates.
     */
    private function ensureOrganizationScope(EmailTemplate $template): void
    {
        if ($template->organization_id !== null
            && $template->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
