<?php

namespace App\Http\Resources;

use App\Models\TicketTrelloConnection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TicketTrelloConnection */
class TicketTrelloConnectionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_id' => $this->ticket_id,
            'board_id' => $this->board_id,
            'board_name' => $this->board_name,
            'board_url' => $this->board_url,
            'card_id' => $this->card_id,
            'card_url' => $this->card_url,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
