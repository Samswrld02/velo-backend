<?php

namespace App\Http\Resources;

use App\Models\TicketNotepadEntry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/** @mixin TicketNotepadEntry */
class TicketNotepadEntryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_id' => $this->ticket_id,
            'entry_type' => $this->entry_type,
            'content' => $this->content,
            'file_url' => $this->file_url ? Storage::disk('public')->url($this->file_url) : null,
            'file_name' => $this->file_name,
            'language' => $this->language,
            'order_index' => $this->order_index,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
            'mentions' => $this->whenLoaded('mentionedUsers', fn () => $this->mentionedUsers->map(fn (User $user): array => [
                'user_id' => $user->id,
                'name' => $user->name,
                'mentioned_at' => $user->pivot->created_at->toISOString(),
            ])->values()->all(), []),
        ];
    }
}
