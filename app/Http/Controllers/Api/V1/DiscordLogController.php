<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Discord\StoreDiscordLogRequest;
use App\Jobs\SendDiscordLogJob;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class DiscordLogController extends Controller
{
    public function store(StoreDiscordLogRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            ActivityLog::create([
                'organization_id' => app('current_organization_id'),
                'inbox_id' => $validated['inbox_id'],
                'ticket_id' => $validated['ticket_id'],
                'ticket_number' => $validated['ticket_number'],
                'ticket_subject' => $validated['ticket_subject'],
                'event_type' => $validated['event_type'],
                'actor_name' => $validated['actor_name'],
                'actor_id' => $validated['actor_id'] ?? $request->user()?->id,
                'details' => $validated['details'] ?? [],
            ]);
        } catch (\Throwable $e) {
            Log::error('ActivityLog insert failed: '.$e->getMessage());
        }

        SendDiscordLogJob::dispatch(
            $validated['inbox_id'],
            $validated['ticket_id'],
            $validated['event_type'],
            array_merge($validated['details'] ?? [], [
                'actorName' => $validated['actor_name'],
            ]),
        );

        return response()->json(['success' => true]);
    }
}
