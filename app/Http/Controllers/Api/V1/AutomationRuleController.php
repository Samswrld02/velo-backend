<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Automation\StoreAutomationRuleRequest;
use App\Http\Requests\Automation\UpdateAutomationRuleRequest;
use App\Http\Resources\AutomationRuleResource;
use App\Models\Inbox;
use App\Models\InboxAutomationRule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AutomationRuleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', InboxAutomationRule::class);

        $orgId = app('current_organization_id');

        $query = InboxAutomationRule::whereHas('inbox', function ($q) use ($orgId): void {
            $q->withoutGlobalScopes()->where('organization_id', $orgId);
        })->with('actions');

        if ($request->has('filter.inbox_id')) {
            $inboxId = $request->input('filter.inbox_id');
            $inboxExists = Inbox::withoutGlobalScopes()
                ->where('id', $inboxId)
                ->where('organization_id', $orgId)
                ->exists();

            if (! $inboxExists) {
                return response()->json(['message' => 'De opgegeven inbox behoort niet tot deze organisatie.', 'code' => ErrorCode::InboxNotInOrg->value], 422);
            }

            $query->where('inbox_id', $inboxId);
        }

        $rules = $query->get();

        return response()->json(AutomationRuleResource::collection($rules));
    }

    public function show(InboxAutomationRule $automationRule): AutomationRuleResource
    {
        $this->ensureOrganizationScope($automationRule);
        $this->authorize('view', $automationRule);

        $automationRule->load('actions.template');

        return new AutomationRuleResource($automationRule);
    }

    public function store(StoreAutomationRuleRequest $request): JsonResponse
    {
        $this->authorize('create', InboxAutomationRule::class);

        $rule = InboxAutomationRule::create($request->validated());

        $rule->load('actions');

        return (new AutomationRuleResource($rule))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateAutomationRuleRequest $request, InboxAutomationRule $automationRule): AutomationRuleResource
    {
        $this->ensureOrganizationScope($automationRule);
        $this->authorize('update', $automationRule);

        $automationRule->update($request->validated());

        $automationRule->load('actions');

        return new AutomationRuleResource($automationRule);
    }

    public function destroy(InboxAutomationRule $automationRule): Response
    {
        $this->ensureOrganizationScope($automationRule);
        $this->authorize('delete', $automationRule);

        $automationRule->delete();

        return response()->noContent();
    }

    private function ensureOrganizationScope(InboxAutomationRule $rule): void
    {
        $orgId = $rule->inbox()->withoutGlobalScopes()->value('organization_id');

        if ($orgId !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
