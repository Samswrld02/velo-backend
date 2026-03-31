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
        return $this->hasAccess($user, $notification);
    }

    public function update(User $user, Notification $notification): bool
    {
        return $this->hasAccess($user, $notification);
    }

    public function delete(User $user, Notification $notification): bool
    {
        return $this->hasAccess($user, $notification);
    }

    private function hasAccess(User $user, Notification $notification): bool
    {
        if ($notification->inbox_id) {
            return InboxUser::where('inbox_id', $notification->inbox_id)
                ->where('user_id', $user->id)
                ->exists();
        }

        return $notification->user_id === $user->id;
    }
}
