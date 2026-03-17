<?php

namespace App\Policies;

use App\Models\InboxUser;
use App\Models\Notification;
use App\Models\User;

class NotificationPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Notification $notification): bool
    {
        return $this->hasInboxAccess($user, $notification->inbox_id);
    }

    public function update(User $user, Notification $notification): bool
    {
        return $this->hasInboxAccess($user, $notification->inbox_id);
    }

    public function delete(User $user, Notification $notification): bool
    {
        return $this->hasInboxAccess($user, $notification->inbox_id);
    }

    private function hasInboxAccess(User $user, ?string $inboxId): bool
    {
        if (! $inboxId) {
            return false;
        }

        return InboxUser::where('inbox_id', $inboxId)
            ->where('user_id', $user->id)
            ->exists();
    }
}
