<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\HandlePostmarkInboundJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PostmarkInboundController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        HandlePostmarkInboundJob::dispatch($request->json()->all())
            ->onQueue('email');

        return response()->json(['status' => 'accepted']);
    }
}
