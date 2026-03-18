<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Automation\StoreAutomationActionRequest;
use App\Http\Requests\Automation\UpdateAutomationActionRequest;
use App\Http\Resources\AutomationActionResource;
use App\Models\InboxAutomationAction;
use App\Models\InboxAutomationRule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class AutomationActionController extends Controller
{
    public function index(InboxAutomationRule $rule): JsonResponse
    {
        $this->ensureRuleScope($rule);
        $this->authorize('view', $rule);

        $actions = $rule->actions()->orderBy('order_index')->with('template')->get();

        return response()->json(AutomationActionResource::collection($actions));
    }

    public function store(StoreAutomationActionRequest $request, InboxAutomationRule $rule): JsonResponse
    {
        $this->ensureRuleScope($rule);
        $this->authorize('update', $rule);

        $validated = $request->validated();
        $validated['rule_id'] = $rule->id;

        if (! isset($validated['order_index'])) {
            $validated['order_index'] = ($rule->actions()->max('order_index') ?? -1) + 1;
        }

        $action = InboxAutomationAction::create($validated);

        $action->load('template');

        return (new AutomationActionResource($action))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateAutomationActionRequest $request, InboxAutomationRule $rule, InboxAutomationAction $action): AutomationActionResource
    {
        $this->ensureRuleScope($rule);
        $this->ensureActionBelongsToRule($rule, $action);
        $this->authorize('update', $rule);

        $action->update($request->validated());

        $action->load('template');

        return new AutomationActionResource($action);
    }

    public function destroy(InboxAutomationRule $rule, InboxAutomationAction $action): Response
    {
        $this->ensureRuleScope($rule);
        $this->ensureActionBelongsToRule($rule, $action);
        $this->authorize('delete', $rule);

        $action->delete();

        return response()->noContent();
    }

    private function ensureRuleScope(InboxAutomationRule $rule): void
    {
        $orgId = $rule->inbox()->withoutGlobalScopes()->value('organization_id');

        if ($orgId !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }

    private function ensureActionBelongsToRule(InboxAutomationRule $rule, InboxAutomationAction $action): void
    {
        if ($action->rule_id !== $rule->id) {
            throw new ModelNotFoundException;
        }
    }
}
