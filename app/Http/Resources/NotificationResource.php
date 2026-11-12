<?php

namespace App\Http\Resources;

use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Notification */
class NotificationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'inbox_id' => $this->inbox_id,
            'ticket_id' => $this->ticket_id,
            'ticket_notepad_entry_id' => $this->ticket_notepad_entry_id,
            'ticket_message_id' => $this->ticket_message_id,
            'crm_deal_id' => $this->crm_deal_id,
            'user_id' => $this->user_id,
            'type' => $this->type,
            'customer_name' => $this->customer_name,
            'subject' => $this->subject,
            'preview' => $this->preview,
            'link_path' => $this->link_path,
            'ticket_number' => $this->ticket_number,
            'is_read' => $this->is_read,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
