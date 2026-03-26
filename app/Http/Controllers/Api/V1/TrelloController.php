<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Trello\StoreTrelloCardRequest;
use App\Http\Requests\Trello\StoreTrelloConnectionRequest;
use App\Http\Resources\TicketTrelloConnectionResource;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketTrelloConnection;
use App\Services\TrelloService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class TrelloController extends Controller
{
    public function __construct(
        private readonly TrelloService $trelloService,
    ) {}

    public function oauthUrl(): JsonResponse
    {
        $apiKey = config('services.trello.key');

        if (! $apiKey) {
            return response()->json(['message' => 'Trello API-sleutel niet geconfigureerd.', 'code' => ErrorCode::TrelloApiKeyMissing->value], 422);
        }

        $url = 'https://trello.com/1/authorize?'.http_build_query([
            'expiration' => 'never',
            'name' => 'Velo Helpdesk',
            'scope' => 'read,write',
            'response_type' => 'token',
            'callback_method' => 'postMessage',
            'return_url' => config('app.frontend_url'),
            'key' => $apiKey,
        ]);

        return response()->json(['url' => $url]);
    }

    public function boards(): JsonResponse
    {
        $token = $this->getOrgTrelloToken();

        try {
            $boards = $this->trelloService->getBoards($token);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($boards);
    }

    public function boardLists(string $boardId): JsonResponse
    {
        $token = $this->getOrgTrelloToken();

        try {
            $lists = $this->trelloService->getLists($token, $boardId);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($lists);
    }

    public function createCard(StoreTrelloCardRequest $request): JsonResponse
    {
        $token = $this->getOrgTrelloToken();

        try {
            $card = $this->trelloService->createCard(
                $token,
                $request->validated('list_id'),
                $request->validated('name'),
                $request->validated('description') ?? '',
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($card, 201);
    }

    public function showConnection(Ticket $ticket): TicketTrelloConnectionResource|JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('view', $ticket);

        $connection = TicketTrelloConnection::where('ticket_id', $ticket->id)->firstOrFail();

        return new TicketTrelloConnectionResource($connection);
    }

    public function storeConnection(StoreTrelloConnectionRequest $request, Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        $connection = TicketTrelloConnection::updateOrCreate(
            ['ticket_id' => $ticket->id],
            [
                ...$request->validated(),
                'created_by' => $request->user()->id,
            ],
        );

        return (new TicketTrelloConnectionResource($connection))
            ->response()
            ->setStatusCode(201);
    }

    public function destroyConnection(Ticket $ticket): Response|JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        TicketTrelloConnection::where('ticket_id', $ticket->id)->delete();

        return response()->noContent();
    }

    private function getOrgTrelloToken(): string
    {
        $org = Organization::withoutGlobalScopes()->find(app('current_organization_id'));
        $token = $org?->trello_api_token;

        if (! $token) {
            abort(response()->json(['message' => 'Organisatie heeft geen Trello-token geconfigureerd.', 'code' => ErrorCode::TrelloTokenMissing->value], 422));
        }

        return $token;
    }

    private function ensureOrganizationScope(Ticket $ticket): void
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
