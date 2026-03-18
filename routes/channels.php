<?php

use App\Models\InboxUser;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('org.{orgId}', function (User $user, string $orgId): bool {
    return $user->isAdmin() || OrganizationUser::where('organization_id', $orgId)
        ->where('user_id', $user->id)
        ->exists();
});

Broadcast::channel('ticket.{ticketId}', function (User $user, string $ticketId): bool {
    $ticket = Ticket::withoutGlobalScopes()->find($ticketId);

    if (! $ticket) {
        return false;
    }

    return $user->isAdmin() || InboxUser::where('inbox_id', $ticket->inbox_id)
        ->where('user_id', $user->id)
        ->exists();
});

Broadcast::channel('user.{userId}', function (User $user, string $userId): bool {
    return $user->id === $userId;
});

Broadcast::channel('admin', function (User $user): bool {
    return $user->isAdmin();
});
