<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CronJob\UpdateCronJobRequest;
use App\Http\Resources\CronExecutionLogResource;
use App\Http\Resources\CronJobResource;
use App\Jobs\SyncGmailInboxJob;
use App\Models\CronJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CronJobController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return CronJobResource::collection(
            CronJob::orderBy('name')->get()
        );
    }

    public function update(UpdateCronJobRequest $request, CronJob $job): CronJobResource
    {
        $job->update($request->validated());

        return new CronJobResource($job->fresh());
    }

    public function trigger(CronJob $job): JsonResponse
    {
        /** @var array<string, callable> */
        $jobMap = [
            'gmail_sync' => fn () => SyncGmailInboxJob::dispatch(),
        ];

        if (! isset($jobMap[$job->function_name])) {
            return response()->json(['message' => 'Onbekende job functienaam.'], 422);
        }

        ($jobMap[$job->function_name])();

        return response()->json(['message' => 'Job ingepland.'], 202);
    }

    public function logs(CronJob $job): AnonymousResourceCollection
    {
        $logs = $job->executionLogs()
            ->latest('started_at')
            ->paginate(10);

        return CronExecutionLogResource::collection($logs);
    }
}
