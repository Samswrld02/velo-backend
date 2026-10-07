<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketNotepadEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class NotepadMentionService
{
    /**
     * Matches the stored mention format "@[Name](user-uuid)" and captures the uuid.
     */
    private const MENTION_PATTERN = '/@\[[^\]]+\]\(([0-9a-fA-F-]{36})\)/';

    /**
     * Extract the unique user ids mentioned in notepad content.
     *
     * @return list<string>
     */
    public function extractMentionedUserIds(?string $content): array
    {
        if ($content === null || $content === '') {
            return [];
        }

        preg_match_all(self::MENTION_PATTERN, $content, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Sync the mentions of a notepad entry with its content.
     *
     * Only users who may view the ticket are kept, the author is never mentioned,
     * and only users that were not mentioned before are returned so they are notified once.
     *
     * @return Collection<int, User>
     */
    public function syncMentions(TicketNotepadEntry $entry, User $author): Collection
    {
        $mentionableUserIds = $entry->entry_type === 'text'
            ? $this->mentionableUsers(
                $entry->ticket()->withoutGlobalScopes()->firstOrFail(),
                $this->extractMentionedUserIds($entry->content),
                $author,
            )->modelKeys()
            : [];

        $changes = $entry->mentionedUsers()->sync($mentionableUserIds);

        return User::query()->whereKey($changes['attached'])->get();
    }

    /**
     * @param  list<string>  $userIds
     * @return Collection<int, User>
     */
    private function mentionableUsers(Ticket $ticket, array $userIds, User $author): Collection
    {
        if ($userIds === []) {
            return new Collection;
        }

        return User::query()
            ->whereKey($userIds)
            ->whereKeyNot($author->getKey())
            ->where('active', true)
            ->whereHas('organizations', fn ($query) => $query->whereKey($ticket->organization_id))
            ->get()
            ->filter(fn (User $user): bool => $user->can('view', $ticket))
            ->values();
    }
}
