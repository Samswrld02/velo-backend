<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Discord\UpdateDiscordHookRequest;
use App\Http\Resources\InboxResource;
use App\Models\Inbox;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class DiscordHookController extends Controller
{
    public function update(UpdateDiscordHookRequest $request, Inbox $inbox): InboxResource
    {
        $this->ensureOrganizationScope($inbox);
        $this->authorize('update', $inbox);

        $inbox->update($request->validated());

        return new InboxResource($inbox->fresh());
    }

    private function ensureOrganizationScope(Inbox $inbox): void
    {
        if ($inbox->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
