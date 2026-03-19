<?php

namespace App\Http\Controllers\Api\V1;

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

    public function boards(): JsonResponse
    {
        $token = $this->getOrgTrelloToken();

        $boards = $this->trelloService->getBoards($token);

        return response()->json($boards);
    }

    public function boardLists(string $boardId): JsonResponse
    {
        $token = $this->getOrgTrelloToken();

        $lists = $this->trelloService->getLists($token, $boardId);

        return response()->json($lists);
    }

    public function createCard(StoreTrelloCardRequest $request): JsonResponse
    {
        $token = $this->getOrgTrelloToken();

        $card = $this->trelloService->createCard(
            $token,
            $request->validated('list_id'),
            $request->validated('name'),
            $request->validated('description') ?? '',
        );

        return response()->json($card, 201);
    }

    public function showConnection(Ticket $ticket): TicketTrelloConnectionResource
    {
        $this->ensureOrganizationScope($ticket);

        $connection = TicketTrelloConnection::where('ticket_id', $ticket->id)->firstOrFail();

        return new TicketTrelloConnectionResource($connection);
    }

    public function storeConnection(StoreTrelloConnectionRequest $request, Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);

        $connection = TicketTrelloConnection::create([
            ...$request->validated(),
            'ticket_id' => $ticket->id,
            'created_by' => $request->user()->id,
        ]);

        return (new TicketTrelloConnectionResource($connection))
            ->response()
            ->setStatusCode(201);
    }

    public function destroyConnection(Ticket $ticket): Response
    {
        $this->ensureOrganizationScope($ticket);

        TicketTrelloConnection::where('ticket_id', $ticket->id)->delete();

        return response()->noContent();
    }

    private function getOrgTrelloToken(): string
    {
        $org = Organization::withoutGlobalScopes()->find(app('current_organization_id'));
        $token = $org?->trello_api_token;

        if (! $token) {
            abort(422, 'Organisatie heeft geen Trello-token geconfigureerd.');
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
