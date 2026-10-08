<?php

namespace App\Services;

use App\Enums\MessageVisibility;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TicketNotepadEntry;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class MentionService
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
        $userIds = $entry->entry_type === 'text'
            ? $this->extractMentionedUserIds($entry->content)
            : [];

        return $this->syncMentionedUsers(
            $entry->mentionedUsers(),
            $entry->ticket()->withoutGlobalScopes()->firstOrFail(),
            $userIds,
            $author,
        );
    }

    /**
     * Extract the unique user ids of mention spans in rich text HTML:
     * <span data-type="mention" data-id="{user id}">.
     *
     * @return list<string>
     */
    public function extractMentionedUserIdsFromHtml(?string $html): array
    {
        if ($html === null || ! str_contains($html, 'data-type="mention"')) {
            return [];
        }

        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

        $userIds = [];
        foreach ((new DOMXPath($document))->query('//span[@data-type="mention"][@data-id]') as $span) {
            if ($span instanceof DOMElement) {
                $userIds[] = $span->getAttribute('data-id');
            }
        }

        return array_values(array_unique($userIds));
    }

    /**
     * Sync the mentions of an internal note in the thread. Public replies to the customer never mention colleagues.
     *
     * @return Collection<int, User>
     */
    public function syncMessageMentions(TicketMessage $message, User $author): Collection
    {
        $userIds = $message->visibility === MessageVisibility::Internal
            ? $this->extractMentionedUserIdsFromHtml($message->body)
            : [];

        return $this->syncMentionedUsers(
            $message->mentionedUsers(),
            $message->ticket()->withoutGlobalScopes()->firstOrFail(),
            $userIds,
            $author,
        );
    }

    /**
     * @param  BelongsToMany<User, Model>  $relation
     * @param  list<string>  $userIds
     * @return Collection<int, User>
     */
    private function syncMentionedUsers(BelongsToMany $relation, Ticket $ticket, array $userIds, User $author): Collection
    {
        $changes = $relation->sync($this->mentionableUsers($ticket, $userIds, $author)->modelKeys());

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

        return $this->usersWhoCanBeMentioned($ticket, $author, $userIds);
    }

    /**
     * Colleagues the author may mention on this ticket: active, in the same organization,
     * allowed to view the ticket and not the author. Used for the dropdown and when saving,
     * so both always follow the same rules.
     *
     * @param  list<string>|null  $onlyUserIds
     * @return Collection<int, User>
     */
    public function usersWhoCanBeMentioned(Ticket $ticket, User $author, ?array $onlyUserIds = null): Collection
    {
        return User::query()
            ->when($onlyUserIds !== null, fn ($query) => $query->whereKey($onlyUserIds))
            ->whereKeyNot($author->getKey())
            ->where('active', true)
            ->whereHas('organizations', fn ($query) => $query->whereKey($ticket->organization_id))
            ->with('roles')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $user->can('view', $ticket))
            ->values();
    }
}
